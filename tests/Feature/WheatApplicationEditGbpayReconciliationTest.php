<?php

namespace Tests\Feature;

use App\Models\Applicant;
use App\Models\Application;
use App\Models\Bill;
use App\Models\Department;
use App\Models\District;
use App\Models\PsidConfig;
use App\Models\Scheme;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\ApplicationLifecycleService;
use Database\Seeders\RbacHierarchySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WheatApplicationEditGbpayReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected User $ddGilgit;
    protected User $directorAgri;
    protected District $gilgit;
    protected District $skardu;
    protected Department $agriculture;
    protected Scheme $wheatScheme;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->seed(RbacHierarchySeeder::class);

        $this->gilgit = District::firstOrCreate(['id' => 1], ['name' => 'Gilgit', 'code' => 'GLT', 'is_active' => true]);
        $this->skardu = District::firstOrCreate(['id' => 2], ['name' => 'Skardu', 'code' => 'SKD', 'is_active' => true]);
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

        $this->directorAgri = User::factory()->create([
            'department_id' => $this->agriculture->id,
            'is_active' => true,
        ]);
        $this->directorAgri->assignRole('Director Agriculture');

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

        // Configure district seed rates: Gilgit = 6000/bag (50% farmer = 3000/bag), Skardu = 7000/bag (50% farmer = 3500/bag)
        SiteSetting::setValue('wheat_seed_govt_share_pct', '50', 'wheat_mis');
        SiteSetting::setValue('wheat_seed_farmer_share_pct', '50', 'wheat_mis');
        SiteSetting::setValue('wheat_seed_district_rates', json_encode([
            (string) $this->gilgit->id => ['rate' => 6000],
            (string) $this->skardu->id => ['rate' => 7000],
        ]), 'wheat_mis');

        PsidConfig::create([
            'scheme_id' => null,
            'prefix' => '9988',
            'rco' => 'GL-1618',
            'head' => 'C03870',
            'is_active' => true,
        ]);
    }

    private function createApprovedWheatApplication(int $bags = 4): Application
    {
        $applicant = Applicant::create([
            'cnic' => '71101' . random_int(10000000, 99999999),
            'full_name' => 'Initial Farmer Name',
            'father_name' => 'Father Name',
            'phone' => '03121234567',
            'email' => 'initial@example.com',
            'district_id' => $this->gilgit->id,
            'tehsil' => 'Gilgit',
            'village' => 'Jutial',
            'land_location' => 'Plot 1',
        ]);

        $app = Application::create([
            'application_no' => 'ALF-WHT-' . random_int(10000, 99999),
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
            ['approved_quantity' => $bags, 'note' => 'Approved for challan']
        );
    }

    public function test_dd_changing_bags_on_approved_wheat_application_reconciles_gbpay_bill_and_generates_new_challan(): void
    {
        $app = $this->createApprovedWheatApplication(4);
        $oldBill = $app->bills()->where('status', 'pending')->firstOrFail();
        $oldPsid = $oldBill->psid;
        $oldChallanNo = $app->challan_no;

        $this->assertSame(12000, $oldBill->bill_amount); // 4 bags * 6000 * 50%

        // DD updates approved_quantity from 4 bags to 7 bags
        $response = $this->actingAs($this->ddGilgit)
            ->put(route('admin.applications.update', $app), [
                'full_name' => 'Initial Farmer Name',
                'father_name' => 'Father Name',
                'phone' => '03121234567',
                'email' => 'initial@example.com',
                'gender' => 'male',
                'district_id' => $this->gilgit->id,
                'tehsil' => 'Gilgit',
                'village' => 'Jutial',
                'demanded_quantity' => 4,
                'approved_quantity' => 7,
                'allocated_quantity' => 4, // untouched in form; should sync to 7
                'modification_reason' => 'Revised approved wheat seed bags from 4 to 7 after verification.',
            ]);

        $response->assertRedirect(route('admin.applications.show', $app))
            ->assertSessionHas('success');

        $app->refresh();
        $oldBill->refresh();

        // Old bill cancelled
        $this->assertSame('cancelled', $oldBill->status);

        // New bill created with updated amount (7 * 6000 * 50% = 21000) and new PSID
        $newBill = $app->bills()->where('status', 'pending')->firstOrFail();
        $this->assertNotSame($oldBill->bill_id, $newBill->bill_id);
        $this->assertNotSame($oldPsid, $newBill->psid);
        $this->assertSame(21000, $newBill->bill_amount);
        $this->assertSame(7.0, (float) ($newBill->challan_data['approved_bags'] ?? 0));

        // Application updated with new challan number, PSID, amount, and stored PDF
        $this->assertSame(7.0, (float) $app->approved_quantity);
        $this->assertSame(7, (int) $app->allocated_quantity);
        $this->assertSame(21000, (int) $app->challan_amount);
        $this->assertSame($newBill->psid, $app->psid);
        $this->assertSame($oldChallanNo . '-R1', $app->challan_no);
        $this->assertNotNull($app->challan_file_path);
        Storage::disk('public')->assertExists($app->challan_file_path);
    }

    public function test_dd_changing_applicant_details_on_approved_application_reconciles_bill_and_generates_new_challan(): void
    {
        $app = $this->createApprovedWheatApplication(5);
        $oldBill = $app->bills()->where('status', 'pending')->firstOrFail();
        $oldChallanNo = $app->challan_no;

        $response = $this->actingAs($this->ddGilgit)
            ->put(route('admin.applications.update', $app), [
                'full_name' => 'Updated Applicant Full Name',
                'father_name' => 'Father Name',
                'phone' => '03459998877',
                'email' => 'updated@example.com',
                'gender' => 'male',
                'district_id' => $this->gilgit->id,
                'tehsil' => 'Danyore',
                'village' => 'Danyore',
                'demanded_quantity' => 5,
                'approved_quantity' => 5,
                'allocated_quantity' => 5,
                'modification_reason' => 'Corrected applicant name and mobile number on request.',
            ]);

        $response->assertRedirect(route('admin.applications.show', $app));

        $app->refresh();
        $oldBill->refresh();

        $this->assertSame('cancelled', $oldBill->status);

        $newBill = $app->bills()->where('status', 'pending')->firstOrFail();
        $this->assertSame(15000, $newBill->bill_amount); // 5 * 6000 * 50%
        $this->assertSame('Updated Applicant Full Name', $newBill->challan_data['applicant_name']);
        $this->assertSame('03459998877', $newBill->challan_data['applicant_phone']);
        $this->assertSame('updated@example.com', $newBill->challan_data['applicant_email']);
        $this->assertSame($oldChallanNo . '-R1', $app->challan_no);
        $this->assertSame($newBill->challan_no ?? $app->challan_no, $newBill->challan_data['challan_no']);
        $this->assertNotNull($app->challan_file_path);
        Storage::disk('public')->assertExists($app->challan_file_path);
    }

    public function test_director_changing_district_and_bags_recalculates_amount_from_new_district_rate(): void
    {
        $app = $this->createApprovedWheatApplication(4);
        $oldBill = $app->bills()->where('status', 'pending')->firstOrFail();

        // Director Agriculture changes district from Gilgit (6000/bag) to Skardu (7000/bag) and bags to 6
        // Note: form submits old challan_amount (12000); system must recalculate 6 * 7000 * 50% = 21000
        $response = $this->actingAs($this->directorAgri)
            ->put(route('admin.applications.update', $app), [
                'full_name' => 'Initial Farmer Name',
                'father_name' => 'Father Name',
                'phone' => '03121234567',
                'email' => 'initial@example.com',
                'gender' => 'male',
                'district_id' => $this->skardu->id,
                'tehsil' => 'Skardu',
                'village' => 'Skardu',
                'demanded_quantity' => 6,
                'approved_quantity' => 6,
                'allocated_quantity' => 6,
                'challan_amount' => 12000, // unchanged old value submitted by edit form
                'modification_reason' => 'Transferred district to Skardu and updated approved bags to 6.',
            ]);

        $response->assertRedirect(route('admin.applications.show', $app));

        $app->refresh();
        $oldBill->refresh();

        $this->assertSame('cancelled', $oldBill->status);
        $newBill = $app->bills()->where('status', 'pending')->firstOrFail();
        $this->assertSame(21000, $newBill->bill_amount); // 6 * 7000 * 50%
        $this->assertSame(21000, (int) $app->challan_amount);
        $this->assertSame($this->skardu->code, $newBill->challan_data['district_name']);
    }

    public function test_non_approved_application_edit_does_not_create_gbpay_bill_or_challan(): void
    {
        $applicant = Applicant::create([
            'cnic' => '7110199998888',
            'full_name' => 'Unapproved Farmer',
            'father_name' => 'Father',
            'phone' => '03129998888',
            'district_id' => $this->gilgit->id,
        ]);

        $app = Application::create([
            'application_no' => 'ALF-WHT-UNAPPR',
            'scheme_id' => $this->wheatScheme->id,
            'applicant_id' => $applicant->id,
            'district_id' => $this->gilgit->id,
            'department_id' => $this->agriculture->id,
            'status' => 'pending',
            'current_stage' => Application::STAGE_UNDER_REVIEW,
            'demanded_quantity' => 4,
            'submitted_at' => now(),
        ]);

        $response = $this->actingAs($this->ddGilgit)
            ->put(route('admin.applications.update', $app), [
                'full_name' => 'Unapproved Farmer Edited',
                'father_name' => 'Father',
                'phone' => '03129998877',
                'district_id' => $this->gilgit->id,
                'demanded_quantity' => 6,
                'modification_reason' => 'Corrected unapproved application details.',
            ]);

        $response->assertRedirect(route('admin.applications.show', $app));

        $app->refresh();
        $this->assertNull($app->challan_no);
        $this->assertNull($app->psid);
        $this->assertNull($app->challan_file_path);
        $this->assertDatabaseCount('bills', 0);
    }

    public function test_reconcile_pending_wheat_bills_command_updates_mismatched_pending_bills_only(): void
    {
        $app = $this->createApprovedWheatApplication(5);
        $bill = $app->bills()->where('status', 'pending')->firstOrFail();

        // Simulate a stale/incorrect pending bill amount (e.g. 9000 instead of 15000 = 5 * 6000 * 50%)
        $bill->update(['bill_amount' => 9000]);
        $app->update(['challan_amount' => 9000]);

        $this->artisan('gbpay:reconcile-pending-wheat-bills')
            ->assertExitCode(0);

        $bill->refresh();
        $app->refresh();

        $this->assertSame(15000, $bill->bill_amount);
        $this->assertSame(15000, (int) $app->challan_amount);
    }
}
