<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\Department;
use App\Models\District;
use App\Models\Scheme;
use App\Models\SchemeDistrict;
use App\Models\User;
use App\Services\ApplicationLifecycleService;
use App\Services\QuotaService;
use Database\Seeders\RbacHierarchySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RejectedQuotaAndOverdueChallanRefusalTest extends TestCase
{
    use RefreshDatabase;

    protected User $ddGilgit;
    protected User $fieldOfficer;
    protected District $gilgit;
    protected Department $agriculture;
    protected Scheme $scheme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacHierarchySeeder::class);

        $this->gilgit = District::firstOrCreate(['id' => 1], ['name' => 'Gilgit', 'code' => 'GLT', 'is_active' => true]);
        $this->agriculture = Department::firstOrCreate(
            ['id' => 1],
            ['name' => 'Agriculture Department', 'slug' => 'agriculture', 'is_active' => true]
        );

        $this->ddGilgit = User::factory()->create([
            'district_id' => $this->gilgit->id,
            'department_id' => $this->agriculture->id,
            'is_active' => true,
        ]);
        $this->ddGilgit->assignRole('District Deputy Director');

        $this->fieldOfficer = User::factory()->create([
            'district_id' => $this->gilgit->id,
            'department_id' => $this->agriculture->id,
            'is_active' => true,
        ]);
        $this->fieldOfficer->assignRole('Field Officer');

        $this->scheme = Scheme::create([
            'department_id' => $this->agriculture->id,
            'title' => 'Wheat Seed Quota Test Scheme',
            'slug' => 'wheat-seed-quota-test',
            'type' => 'running',
            'scope' => 'district',
            'status' => 'active',
            'requires_challan' => true,
            'challan_fee_per_unit' => 3000.00,
        ]);

        SchemeDistrict::create([
            'scheme_id' => $this->scheme->id,
            'district_id' => $this->gilgit->id,
            'quota' => 10,
        ]);
    }

    private function makeApp(string $appNo, string $stage, array $extra = []): Application
    {
        $applicant = Applicant::create([
            'cnic' => '71101' . random_int(10000000, 99999999),
            'full_name' => 'Applicant ' . $appNo,
            'father_name' => 'Father',
            'phone' => '0312' . random_int(1000000, 9999999),
            'district_id' => $this->gilgit->id,
        ]);

        return Application::create(array_merge([
            'application_no' => $appNo,
            'scheme_id' => $this->scheme->id,
            'applicant_id' => $applicant->id,
            'district_id' => $this->gilgit->id,
            'department_id' => $this->agriculture->id,
            'status' => 'pending',
            'current_stage' => $stage,
            'demanded_quantity' => 4,
            'submitted_at' => now(),
        ], $extra));
    }

    public function test_rejecting_approved_application_removes_reserved_quota_from_calculations(): void
    {
        $quotaService = app(QuotaService::class);
        $lifecycle = app(ApplicationLifecycleService::class);

        $app = $this->makeApp('ALF-QUOTA-01', Application::STAGE_UNDER_REVIEW, ['demanded_quantity' => 6]);

        $approved = $lifecycle->transition($app, Application::STAGE_APPROVED, $this->ddGilgit, [
            'approved_quantity' => 6,
            'note' => 'Approved 6 bags',
        ]);

        $this->assertSame(Application::STAGE_CHALLAN_ISSUED, $approved->current_stage);
        $statusBefore = $quotaService->status($this->scheme, $this->gilgit->id);
        $this->assertSame(6, $statusBefore['used']);
        $this->assertSame(4, $statusBefore['remaining']);

        // DD rejects the application
        $rejected = $lifecycle->transition($approved, Application::STAGE_REJECTED, $this->ddGilgit, [
            'rejection_reason' => 'Challan not deposited in time',
        ]);

        $this->assertSame(Application::STAGE_REJECTED, $rejected->current_stage);
        $this->assertNull($rejected->approved_quantity);
        $this->assertNull($rejected->allocated_quantity);
        $this->assertSame('cancelled', $rejected->bills()->first()->status);

        // Quota reserved is completely removed
        $statusAfter = $quotaService->status($this->scheme, $this->gilgit->id);
        $this->assertSame(0, $statusAfter['used']);
        $this->assertSame(10, $statusAfter['remaining']);
    }

    public function test_rejected_applications_are_shown_separately_and_overdue_challans_are_highlighted(): void
    {
        $activeApp = $this->makeApp('ALF-ACTIVE-01', Application::STAGE_UNDER_REVIEW);

        $overdueApp = $this->makeApp('ALF-OVERDUE-01', Application::STAGE_CHALLAN_ISSUED, [
            'status' => 'directorate_approved',
            'approved_quantity' => 4,
            'allocated_quantity' => 4,
            'challan_no' => 'CHL-2026-000100',
            'challan_due_date' => now()->subDays(3)->toDateString(),
        ]);

        $futureChallanApp = $this->makeApp('ALF-FUTURE-01', Application::STAGE_CHALLAN_ISSUED, [
            'status' => 'directorate_approved',
            'approved_quantity' => 3,
            'challan_no' => 'CHL-2026-000101',
            'challan_due_date' => now()->addDays(5)->toDateString(),
        ]);

        $rejectedApp = $this->makeApp('ALF-REJECTED-01', Application::STAGE_REJECTED, [
            'status' => 'rejected',
            'rejection_reason' => 'Duplicate land record submitted',
        ]);

        // 1. Default Active tab excludes rejected, highlights overdue
        $activeRes = $this->actingAs($this->ddGilgit)
            ->get(route('admin.applications.index'));

        $activeRes->assertOk()
            ->assertSee('ALF-ACTIVE-01')
            ->assertSee('ALF-OVERDUE-01')
            ->assertSee('ALF-FUTURE-01')
            ->assertSee('Overdue by 3 day(s)')
            ->assertSee('table-danger')
            ->assertDontSee('ALF-REJECTED-01');

        // 2. Rejected tab shows only rejected applications with reason
        $rejectedRes = $this->actingAs($this->ddGilgit)
            ->get(route('admin.applications.index', ['tab' => 'rejected']));

        $rejectedRes->assertOk()
            ->assertSee('ALF-REJECTED-01')
            ->assertSee('Duplicate land record submitted')
            ->assertDontSee('ALF-ACTIVE-01')
            ->assertDontSee('ALF-OVERDUE-01');

        // 3. Overdue Challans tab shows only unpaid overdue challans
        $overdueRes = $this->actingAs($this->ddGilgit)
            ->get(route('admin.applications.index', ['tab' => 'overdue']));

        $overdueRes->assertOk()
            ->assertSee('ALF-OVERDUE-01')
            ->assertSee('Refuse Selected')
            ->assertDontSee('ALF-FUTURE-01')
            ->assertDontSee('ALF-ACTIVE-01')
            ->assertDontSee('ALF-REJECTED-01');
    }

    public function test_dd_can_bulk_refuse_overdue_challan_applications_and_release_quota(): void
    {
        $overdueOne = $this->makeApp('ALF-BULK-01', Application::STAGE_CHALLAN_ISSUED, [
            'status' => 'directorate_approved',
            'approved_quantity' => 5,
            'allocated_quantity' => 5,
            'challan_no' => 'CHL-2026-000201',
            'challan_due_date' => now()->subDays(4)->toDateString(),
        ]);

        $overdueTwo = $this->makeApp('ALF-BULK-02', Application::STAGE_DORMANT, [
            'status' => 'directorate_approved',
            'approved_quantity' => 3,
            'allocated_quantity' => 3,
            'challan_no' => 'CHL-2026-000202',
            'challan_due_date' => now()->subDays(10)->toDateString(),
        ]);

        $quotaService = app(QuotaService::class);
        $this->assertSame(5, $quotaService->usedSlots($this->scheme->id, $this->gilgit->id));

        // Field officer is forbidden from bulk-refusing
        $this->actingAs($this->fieldOfficer)
            ->post(route('admin.applications.bulk-reject-overdue'), [
                'application_ids' => [$overdueOne->id],
                'rejection_reason' => 'Unauthorized',
            ])
            ->assertForbidden();

        // DD bulk refuses both overdue applications
        $res = $this->actingAs($this->ddGilgit)
            ->post(route('admin.applications.bulk-reject-overdue'), [
                'application_ids' => [$overdueOne->id, $overdueTwo->id],
                'rejection_reason' => 'Challan upload / payment deadline expired.',
            ]);

        $res->assertRedirect()
            ->assertSessionHas('success');

        $overdueOne->refresh();
        $overdueTwo->refresh();

        $this->assertSame(Application::STAGE_REJECTED, $overdueOne->current_stage);
        $this->assertSame(Application::STAGE_REJECTED, $overdueTwo->current_stage);
        $this->assertSame('Challan upload / payment deadline expired.', $overdueOne->rejection_reason);
        $this->assertSame(0, $quotaService->usedSlots($this->scheme->id, $this->gilgit->id));
    }
}
