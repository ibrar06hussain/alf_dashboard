<?php

namespace Tests\Feature;

use App\Models\AccessAuditLog;
use App\Models\Applicant;
use App\Models\Application;
use App\Models\Bill;
use App\Models\Department;
use App\Models\District;
use App\Models\GbpayResponse;
use App\Models\PsidConfig;
use App\Models\Scheme;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\ApplicationLifecycleService;
use Database\Seeders\RbacHierarchySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DiscardAndRegenerateChallanTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;
    protected User $ddGilgit;
    protected District $gilgit;
    protected Department $agriculture;
    protected Scheme $wheatScheme;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed(RbacHierarchySeeder::class);

        $this->gilgit = District::firstOrCreate(['id' => 1], ['name' => 'Gilgit', 'code' => 'GLT', 'is_active' => true]);
        $this->agriculture = Department::firstOrCreate(
            ['id' => 1],
            ['name' => 'Agriculture Department', 'slug' => 'agriculture', 'is_active' => true]
        );

        $this->superAdmin = User::factory()->create([
            'district_id' => $this->gilgit->id,
            'is_active' => true,
        ]);
        $this->superAdmin->assignRole('Super Admin');

        $this->ddGilgit = User::factory()->create([
            'district_id' => $this->gilgit->id,
            'department_id' => $this->agriculture->id,
            'is_active' => true,
        ]);
        $this->ddGilgit->assignRole('District Deputy Director');

        $this->wheatScheme = Scheme::create([
            'department_id' => $this->agriculture->id,
            'title' => 'Distribution of Wheat Seed (Cost Sharing 50:50)',
            'slug' => 'distribution-of-wheat-seed-cost-sharing',
            'type' => 'running',
            'scope' => 'gb',
            'status' => 'active',
            'requires_challan' => true,
            'challan_fee_per_unit' => 3000.00,
        ]);

        SiteSetting::setValue('wheat_seed_govt_share_pct', '50', 'wheat_mis');
        SiteSetting::setValue('wheat_seed_farmer_share_pct', '50', 'wheat_mis');
        SiteSetting::setValue('wheat_seed_district_rates', json_encode([
            (string) $this->gilgit->id => ['rate' => 6000],
        ]), 'wheat_mis');

        PsidConfig::create([
            'scheme_id' => null,
            'one_link_prefix' => '101530',
            'department_code' => '09',
            'district_code' => '01',
            'department_service_no' => '01',
            'rco' => 'GL-1618',
            'head' => 'C03870',
            'is_active' => true,
        ]);
    }

    private function createApprovedApplicationWithBill(int $bags = 4): Application
    {
        $applicant = Applicant::create([
            'cnic' => '71101' . random_int(10000000, 99999999),
            'full_name' => 'Test Farmer',
            'father_name' => 'Father Name',
            'phone' => '03121234567',
            'district_id' => $this->gilgit->id,
        ]);

        $app = Application::create([
            'application_no' => 'ALF-REGEN-' . random_int(10000, 99999),
            'scheme_id' => $this->wheatScheme->id,
            'applicant_id' => $applicant->id,
            'district_id' => $this->gilgit->id,
            'department_id' => $this->agriculture->id,
            'status' => 'pending',
            'current_stage' => Application::STAGE_UNDER_REVIEW,
            'demanded_quantity' => $bags,
            'submitted_at' => now(),
        ]);

        return app(ApplicationLifecycleService::class)->transition(
            $app,
            Application::STAGE_APPROVED,
            $this->ddGilgit,
            ['approved_quantity' => $bags, 'note' => 'Approved']
        );
    }

    public function test_super_admin_sees_discard_and_regenerate_button_while_non_admin_is_forbidden(): void
    {
        $app = $this->createApprovedApplicationWithBill(4);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.applications.show', $app))
            ->assertOk()
            ->assertSee('Discard &amp; Regenerate Challan', false);

        $this->actingAs($this->ddGilgit)
            ->post(route('admin.applications.regenerate-challan', $app), [
                'reason' => 'Attempt by non-admin',
            ])
            ->assertForbidden();
    }

    public function test_super_admin_can_discard_existing_challan_remove_gbpay_records_audit_and_generate_new_challan_pdf(): void
    {
        $app = $this->createApprovedApplicationWithBill(4);
        $oldBill = $app->bills()->where('status', 'pending')->firstOrFail();
        $oldBillId = $oldBill->bill_id;
        $oldPsid = $oldBill->psid;
        $oldChallanNo = $app->challan_no;

        // Simulate an existing stored old PDF
        $oldPdfPath = "applications/{$app->application_no}/Challan-{$oldChallanNo}.pdf";
        Storage::disk('public')->put($oldPdfPath, 'old-pdf-content');
        $app->update(['challan_file_path' => $oldPdfPath]);

        $this->assertDatabaseHas('bills', ['bill_id' => $oldBillId, 'psid' => $oldPsid]);
        $this->assertDatabaseHas('gbpay_responses', ['bill_id' => $oldBillId, 'psid' => $oldPsid]);

        $response = $this->actingAs($this->superAdmin)
            ->post(route('admin.applications.regenerate-challan', $app), [
                'reason' => 'Applicant requested fresh PSID and challan copy',
            ]);

        $response->assertRedirect()
            ->assertSessionHas('success')
            ->assertSessionHas('regenerated_challan_url', route('applications.challan.download', $app->application_no));

        $app->refresh();

        // 1. Old bill & old gbpay_responses removed from GBPay tables, old PDF deleted
        $this->assertDatabaseMissing('bills', ['bill_id' => $oldBillId]);
        $this->assertDatabaseMissing('bills', ['psid' => $oldPsid]);
        $this->assertDatabaseMissing('gbpay_responses', ['bill_id' => $oldBillId]);
        $this->assertDatabaseMissing('gbpay_responses', ['psid' => $oldPsid]);
        Storage::disk('public')->assertMissing($oldPdfPath);

        // 2. New bill, new PSID, new gbpay_response, new challan_no & new PDF created
        $newBill = $app->bills()->where('status', 'pending')->firstOrFail();
        $this->assertNotSame($oldBillId, $newBill->bill_id);
        $this->assertNotSame($oldPsid, $newBill->psid);
        $this->assertSame($newBill->psid, $app->psid);
        $this->assertSame($oldChallanNo . '-R1', $app->challan_no);
        $this->assertSame(12000, $newBill->bill_amount);

        $this->assertDatabaseHas('gbpay_responses', [
            'bill_id' => $newBill->bill_id,
            'psid' => $newBill->psid,
            'request_type' => 'generate_bill',
        ]);

        $this->assertNotNull($app->challan_file_path);
        Storage::disk('public')->assertExists($app->challan_file_path);

        // 3. Immutable audit trail recorded in AccessAuditLog & ApplicationStatusLog
        $audit = AccessAuditLog::where('action', 'challan_discarded_and_regenerated')
            ->where('target_id', (string) $app->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($oldPsid, $audit->payload['discarded']['psid'] ?? null);
        $this->assertSame($oldChallanNo, $audit->payload['discarded']['challan_no'] ?? null);
        $this->assertSame($newBill->psid, $audit->payload['regenerated']['psid'] ?? null);
        $this->assertSame($app->challan_no, $audit->payload['regenerated']['challan_no'] ?? null);
    }

    public function test_paid_challan_cannot_be_discarded_or_regenerated(): void
    {
        $app = $this->createApprovedApplicationWithBill(4);
        $bill = $app->bills()->where('status', 'pending')->firstOrFail();
        $bill->update(['status' => 'paid', 'paid_at' => now(), 'transaction_id' => 'TXN-999']);
        $app->update(['challan_paid_at' => now(), 'payment_verified_at' => now(), 'gbpay_transaction_id' => 'TXN-999']);

        $response = $this->actingAs($this->superAdmin)
            ->post(route('admin.applications.regenerate-challan', $app), [
                'reason' => 'Should fail',
            ]);

        $response->assertRedirect()
            ->assertSessionHas('error');

        $this->assertDatabaseHas('bills', ['bill_id' => $bill->bill_id, 'status' => 'paid']);
    }
}
