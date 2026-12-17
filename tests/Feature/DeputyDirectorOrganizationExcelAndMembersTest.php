<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\FarmerOrganization;
use App\Models\FarmerOrganizationMember;
use App\Models\User;
use Database\Seeders\RbacHierarchySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DeputyDirectorOrganizationExcelAndMembersTest extends TestCase
{
    use RefreshDatabase;

    protected User $ddGilgit;
    protected User $fieldOfficer;
    protected District $gilgit;
    protected District $skardu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacHierarchySeeder::class);

        $this->gilgit = District::firstOrCreate(['id' => 1], ['name' => 'Gilgit', 'code' => 'GLT', 'is_active' => true]);
        $this->skardu = District::where('name', 'Skardu')->firstOrFail();

        $this->ddGilgit = User::factory()->create([
            'district_id' => $this->gilgit->id,
            'is_active' => true,
        ]);
        $this->ddGilgit->assignRole('District Deputy Director');

        $this->fieldOfficer = User::factory()->create([
            'district_id' => $this->gilgit->id,
            'is_active' => true,
        ]);
        $this->fieldOfficer->assignRole('Field Officer');
    }

    public function test_dd_sees_create_sample_sheet_and_upload_excel_controls(): void
    {
        $response = $this->actingAs($this->ddGilgit)
            ->get(route('admin.organizations.index'));

        $response->assertOk()
            ->assertSee('Download Sample Excel')
            ->assertSee('Upload Excel Sheet')
            ->assertSee('Add New Organization / Village');
    }

    public function test_dd_can_create_organization_with_members_in_assigned_district_and_is_blocked_for_other_district(): void
    {
        $response = $this->actingAs($this->ddGilgit)
            ->post(route('admin.organizations.store'), [
                'district_name' => 'Gilgit',
                'sub_division' => 'Danyore',
                'uc_mc' => 'UC Danyore',
                'village_name' => 'Chilmish Das',
                'organization_name' => 'Chilmish Growers Cooperative',
                'is_vo_formed' => '1',
                'focal_person_name' => 'Karim Ullah',
                'focal_person_phone' => '0345-8161101',
                'members_count' => 1,
                'members' => [
                    [
                        'member_name' => 'Karim Ullah',
                        'father_name' => 'Aman Ullah',
                        'cnic' => '71101-1111111-1',
                        'phone' => '0345-8161101',
                        'designation' => 'President',
                    ],
                    [
                        'member_name' => 'Salman Ali',
                        'father_name' => 'Barkat Ali',
                        'cnic' => '71101-2222222-2',
                        'phone' => '0312-8161102',
                        'designation' => 'Member',
                    ],
                ],
            ]);

        $response->assertRedirect();
        $org = FarmerOrganization::where('village_name', 'Chilmish Das')->firstOrFail();

        // 2 member rows saved -> members_count auto-synced to 2
        $this->assertSame(2, $org->members_count);
        $this->assertDatabaseCount('farmer_organization_members', 2);

        // DD cannot create in another district (Skardu)
        $this->actingAs($this->ddGilgit)
            ->post(route('admin.organizations.store'), [
                'district_name' => 'Skardu',
                'village_name' => 'Skardu Test Village',
                'organization_name' => 'Skardu Org',
            ])
            ->assertForbidden();
    }

    public function test_dd_can_download_sample_excel_sheet(): void
    {
        $response = $this->actingAs($this->ddGilgit)
            ->get(route('admin.organizations.sample-sheet'));

        $response->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml.sheet',
            (string) $response->headers->get('content-type')
        );

        // Field Officer cannot download sample sheet or import
        $this->actingAs($this->fieldOfficer)
            ->get(route('admin.organizations.sample-sheet'))
            ->assertForbidden();
    }

    public function test_dd_can_import_organizations_and_members_excel_scoped_to_assigned_district(): void
    {
        $spreadsheet = new Spreadsheet();
        $orgSheet = $spreadsheet->getActiveSheet();
        $orgSheet->setTitle('Organizations');
        $orgSheet->fromArray([
            ['District', 'Sub Division / Tehsil', 'UC / MC', 'Village Name', 'Organization Name', 'VO Formed (Yes/No)', 'Focal Person Name', 'Focal Person Phone', 'Members Count'],
            ['Gilgit', 'Danyore', 'UC Danyore', 'Sultanabad', 'Sultanabad Farmers VO', 'Yes', 'Tariq Ali', '0345-1112233', 12],
            ['Skardu', 'Skardu', 'MC Skardu', 'Hussainabad', 'Skardu Out-of-Scope VO', 'Yes', 'Other User', '0300-1112233', 9],
        ]);

        $memSheet = $spreadsheet->createSheet();
        $memSheet->setTitle('Members');
        $memSheet->fromArray([
            ['District', 'Village Name', 'Organization Name', 'Member Name', 'Father Name', 'CNIC', 'Phone', 'Designation', 'Is Focal Person (Yes/No)'],
            ['Gilgit', 'Sultanabad', 'Sultanabad Farmers VO', 'Tariq Ali', 'Nadir Ali', '71101-4444444-4', '0345-1112233', 'President', 'Yes'],
            ['Gilgit', 'Sultanabad', 'Sultanabad Farmers VO', 'Zafar Iqbal', 'Iqbal Khan', '71101-5555555-5', '0312-9998877', 'Member', 'No'],
        ]);

        $tempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_orgs_' . uniqid() . '.xlsx';
        (new Xlsx($spreadsheet))->save($tempPath);

        $uploadedFile = new UploadedFile(
            $tempPath,
            'organizations.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $response = $this->actingAs($this->ddGilgit)
            ->post(route('admin.organizations.import'), [
                'excel_file' => $uploadedFile,
            ]);

        @unlink($tempPath);

        $response->assertRedirect()
            ->assertSessionHas('success');

        // Gilgit org + 2 members imported; Skardu org skipped due to DD district scope
        $this->assertDatabaseHas('farmer_organizations', [
            'district_name' => 'Gilgit',
            'village_name' => 'Sultanabad',
            'organization_name' => 'Sultanabad Farmers VO',
            'members_count' => 12,
        ]);
        $this->assertDatabaseMissing('farmer_organizations', [
            'village_name' => 'Hussainabad',
        ]);
        $this->assertDatabaseCount('farmer_organization_members', 2);
    }

    public function test_public_organizations_page_displays_member_counts_and_keeps_member_cnics_private(): void
    {
        $org = FarmerOrganization::create([
            'district_id' => $this->gilgit->id,
            'sheet_code' => 'GLT',
            'division_name' => 'Gilgit',
            'district_name' => 'Gilgit',
            'sub_division' => 'Gilgit',
            'uc_mc' => 'UC Jutial',
            'village_name' => 'Jutial Bala',
            'organization_name' => 'Jutial Seed Cooperative',
            'is_vo_formed' => true,
            'focal_person_name' => 'Ali Hassan',
            'focal_person_phone' => '0345-7778899',
            'members_count' => 18,
            'is_active' => true,
        ]);

        FarmerOrganizationMember::create([
            'farmer_organization_id' => $org->id,
            'member_name' => 'Private Member Secret',
            'cnic' => '7110199999999',
            'phone' => '03110000000',
        ]);

        $response = $this->get(route('organizations.index'));

        $response->assertOk()
            ->assertSee('Total Members')
            ->assertSee('18 Member(s)')
            ->assertDontSee('7110199999999');
    }
}
