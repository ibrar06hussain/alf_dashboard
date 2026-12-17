<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AccessAuditLog;
use App\Models\District;
use App\Models\FarmerOrganization;
use App\Models\FarmerOrganizationMember;
use App\Models\User;
use App\Support\GbGeoCoordinates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FarmerOrganizationController extends Controller
{
    public function index(Request $request): View
    {
        $filters = [
            'division'  => $request->string('division')->trim()->toString(),
            'sheet'     => $request->string('sheet')->trim()->toString(),
            'district'  => $request->string('district')->trim()->toString(),
            'tehsil'    => $request->string('tehsil')->trim()->toString(),
            'uc'        => $request->string('uc')->trim()->toString(),
            'vo_status' => $request->string('vo_status')->trim()->toString(),
            'q'         => $request->string('q')->trim()->toString(),
        ];

        $meta = FarmerOrganization::toBase()->selectRaw('COUNT(*) as cnt, MAX(updated_at) as max_upd')->first();
        $cacheKey = 'fo_admin_analytics_' . ($meta->cnt ?? 0) . '_' . md5((string) ($meta->max_upd ?? '')) . '_' . md5(json_encode($filters));

        $analytics = Cache::remember($cacheKey, 300, function () use ($filters) {
            $allRecords = FarmerOrganization::query()
                ->select(['id', 'district_id', 'sheet_code', 'division_name', 'district_name', 'sub_division', 'uc_mc', 'village_name', 'organization_name', 'is_vo_formed', 'focal_person_name', 'focal_person_phone', 'focal_person_raw', 'members_count', 'is_active'])
                ->orderBy('id')
                ->get();

            return GbGeoCoordinates::buildPageAnalyticsAndFilters($allRecords, $filters);
        });

        $summaryRows     = $analytics['summaryRows'];
        $chartRows       = $analytics['chartRows'];
        $chartLevelLabel = $analytics['chartLevelLabel'];
        $totals          = $analytics['totals'];
        $mapClusters     = $analytics['mapClusters'];
        $tehsilOptions   = $analytics['tehsilOptions'];
        $ucOptions       = $analytics['ucOptions'];

        $activeDivision  = $filters['division'];
        $activeSheet     = $analytics['resolvedSheet'];
        $activeDistrict  = $analytics['resolvedDistrict'];
        $activeTehsil    = $filters['tehsil'];
        $activeUc        = $filters['uc'];
        $voStatus        = $filters['vo_status'];
        $search          = $filters['q'];

        $query = FarmerOrganization::query();
        GbGeoCoordinates::applyFiltersToQuery(
            $query,
            array_merge($filters, ['sheet' => $activeSheet, 'district' => $activeDistrict]),
            $analytics['rawTehsilMap'],
            $analytics['rawUcMap']
        );

        $organizations = $query
            ->with('members')
            ->withCount('members as members_count_relation')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        $user = auth()->user();
        $districts = District::when($user && ! $user->isGlobalScope() && ! empty($user->authorizedDistrictIds()), function ($q) use ($user) {
            $q->whereIn('id', $user->authorizedDistrictIds());
        })->orderBy('name')->get();

        $canManage = $this->userCanManageOrganizations($user);

        return view('admin.organizations.index', compact(
            'summaryRows',
            'chartRows',
            'chartLevelLabel',
            'totals',
            'organizations',
            'districts',
            'canManage',
            'mapClusters',
            'tehsilOptions',
            'ucOptions',
            'activeSheet',
            'activeDistrict',
            'activeDivision',
            'activeTehsil',
            'activeUc',
            'voStatus',
            'search'
        ));
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        if (! $this->userCanManageOrganizations($user)) {
            abort(403, 'Unauthorized to create organizations.');
        }

        $validated = $request->validate([
            'district_name' => ['required', 'string', 'max:100'],
            'division_name' => ['nullable', 'string', 'max:100'],
            'sub_division' => ['nullable', 'string', 'max:150'],
            'uc_mc' => ['nullable', 'string', 'max:150'],
            'village_name' => ['required', 'string', 'max:200'],
            'organization_name' => ['nullable', 'string', 'max:255'],
            'is_vo_formed' => ['nullable', 'boolean'],
            'focal_person_name' => ['nullable', 'string', 'max:150'],
            'focal_person_phone' => ['nullable', 'string', 'max:100'],
            'members_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'members' => ['nullable', 'array'],
            'members.*.member_name' => ['nullable', 'string', 'max:150'],
            'members.*.father_name' => ['nullable', 'string', 'max:150'],
            'members.*.cnic' => ['nullable', 'string', 'max:20'],
            'members.*.phone' => ['nullable', 'string', 'max:30'],
            'members.*.designation' => ['nullable', 'string', 'max:100'],
            'members.*.is_focal_person' => ['nullable'],
        ]);

        $district = $this->resolveDistrictByName($validated['district_name']);
        if (! $this->userCanAccessDistrict($user, $district?->id)) {
            abort(403, 'Unauthorized: You can only create organizations within your assigned district(s).');
        }

        $org = DB::transaction(function () use ($request, $validated, $district, $user) {
            $sheetCode = FarmerOrganization::resolveSheetCode($validated['district_name']);
            $divisionName = ! empty($validated['division_name'])
                ? $validated['division_name']
                : FarmerOrganization::resolveDivisionName($validated['district_name']);

            $orgName = trim((string) ($validated['organization_name'] ?? ''));
            $isFormed = $request->has('is_vo_formed')
                ? $request->boolean('is_vo_formed')
                : ($orgName !== '' && strtolower($orgName) !== 'not formed yet');

            $fpName = trim((string) ($validated['focal_person_name'] ?? ''));
            $fpPhone = trim((string) ($validated['focal_person_phone'] ?? ''));
            $fpRaw = trim($fpName . ' ' . $fpPhone);

            $org = FarmerOrganization::create([
                'district_id' => $district?->id,
                'sheet_code' => $sheetCode,
                'division_name' => $divisionName,
                'district_name' => $district?->name ?? $validated['district_name'],
                'sub_division' => $validated['sub_division'] ?: null,
                'uc_mc' => $validated['uc_mc'] ?: null,
                'village_name' => $validated['village_name'],
                'organization_name' => $isFormed && $orgName !== '' ? $orgName : null,
                'is_vo_formed' => $isFormed,
                'focal_person_name' => $fpName ?: null,
                'focal_person_phone' => $fpPhone ?: null,
                'focal_person_raw' => $fpRaw ?: null,
                'members_count' => (int) ($validated['members_count'] ?? 0),
                'is_active' => true,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $this->syncMembersForOrganization($org, (array) $request->input('members', []), $validated['members_count'] ?? null);

            return $org;
        });

        AccessAuditLog::log('farmer_organization_created', FarmerOrganization::class, (string) $org->id, [
            'village_name' => $org->village_name,
            'organization_name' => $org->organization_name,
            'district_name' => $org->district_name,
            'members_count' => $org->members_count,
        ]);

        return back()->with('success', "Village / Farmer Organization record for '{$org->village_name}' ({$org->district_name}) added successfully ({$org->members_count} member(s)).");
    }

    public function update(Request $request, FarmerOrganization $organization): RedirectResponse
    {
        $user = auth()->user();
        if (! $this->userCanManageOrganizations($user)) {
            abort(403, 'Unauthorized to edit organizations.');
        }

        $currentDistrictId = $organization->district_id ?: $this->resolveDistrictByName($organization->district_name)?->id;
        if (! $this->userCanAccessDistrict($user, $currentDistrictId)) {
            abort(403, 'Unauthorized: You can only edit organizations within your assigned district(s).');
        }

        $validated = $request->validate([
            'district_name' => ['required', 'string', 'max:100'],
            'division_name' => ['nullable', 'string', 'max:100'],
            'sub_division' => ['nullable', 'string', 'max:150'],
            'uc_mc' => ['nullable', 'string', 'max:150'],
            'village_name' => ['required', 'string', 'max:200'],
            'organization_name' => ['nullable', 'string', 'max:255'],
            'is_vo_formed' => ['nullable', 'boolean'],
            'focal_person_name' => ['nullable', 'string', 'max:150'],
            'focal_person_phone' => ['nullable', 'string', 'max:100'],
            'members_count' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'members' => ['nullable', 'array'],
            'members.*.member_name' => ['nullable', 'string', 'max:150'],
            'members.*.father_name' => ['nullable', 'string', 'max:150'],
            'members.*.cnic' => ['nullable', 'string', 'max:20'],
            'members.*.phone' => ['nullable', 'string', 'max:30'],
            'members.*.designation' => ['nullable', 'string', 'max:100'],
            'members.*.is_focal_person' => ['nullable'],
        ]);

        $district = $this->resolveDistrictByName($validated['district_name']);
        if (! $this->userCanAccessDistrict($user, $district?->id)) {
            abort(403, 'Unauthorized: Target district is outside your assigned jurisdiction.');
        }

        DB::transaction(function () use ($request, $validated, $district, $organization, $user) {
            $sheetCode = FarmerOrganization::resolveSheetCode($validated['district_name']);
            $divisionName = ! empty($validated['division_name'])
                ? $validated['division_name']
                : FarmerOrganization::resolveDivisionName($validated['district_name']);

            $orgName = trim((string) ($validated['organization_name'] ?? ''));
            $isFormed = $request->has('is_vo_formed')
                ? $request->boolean('is_vo_formed')
                : ($orgName !== '' && strtolower($orgName) !== 'not formed yet');

            $fpName = trim((string) ($validated['focal_person_name'] ?? ''));
            $fpPhone = trim((string) ($validated['focal_person_phone'] ?? ''));
            $fpRaw = trim($fpName . ' ' . $fpPhone);

            $organization->update([
                'district_id' => $district?->id,
                'sheet_code' => $sheetCode,
                'division_name' => $divisionName,
                'district_name' => $district?->name ?? $validated['district_name'],
                'sub_division' => $validated['sub_division'] ?: null,
                'uc_mc' => $validated['uc_mc'] ?: null,
                'village_name' => $validated['village_name'],
                'organization_name' => $isFormed && $orgName !== '' ? $orgName : null,
                'is_vo_formed' => $isFormed,
                'focal_person_name' => $fpName ?: null,
                'focal_person_phone' => $fpPhone ?: null,
                'focal_person_raw' => $fpRaw ?: null,
                'members_count' => (int) ($validated['members_count'] ?? $organization->members_count ?? 0),
                'updated_by' => $user->id,
            ]);

            if ($request->has('members') || $request->has('members_count')) {
                $this->syncMembersForOrganization($organization, (array) $request->input('members', []), $validated['members_count'] ?? null);
            }
        });

        AccessAuditLog::log('farmer_organization_updated', FarmerOrganization::class, (string) $organization->id, [
            'village_name' => $organization->village_name,
            'organization_name' => $organization->organization_name,
            'district_name' => $organization->district_name,
            'members_count' => $organization->members_count,
        ]);

        return back()->with('success', "Village / Farmer Organization record for '{$organization->village_name}' updated successfully.");
    }

    public function destroy(FarmerOrganization $organization): RedirectResponse
    {
        $user = auth()->user();
        if (! $this->userCanManageOrganizations($user)) {
            abort(403, 'Unauthorized to delete organizations.');
        }

        $currentDistrictId = $organization->district_id ?: $this->resolveDistrictByName($organization->district_name)?->id;
        if (! $this->userCanAccessDistrict($user, $currentDistrictId)) {
            abort(403, 'Unauthorized: You can only delete organizations within your assigned district(s).');
        }

        $village = $organization->village_name;
        $district = $organization->district_name;

        AccessAuditLog::log('farmer_organization_deleted', FarmerOrganization::class, (string) $organization->id, [
            'village_name' => $village,
            'organization_name' => $organization->organization_name,
            'district_name' => $district,
        ]);

        $organization->delete();

        return back()->with('success', "Village / Farmer Organization record for '{$village}' ({$district}) deleted successfully.");
    }

    /**
     * Download a formatted Excel (.xlsx) sample sheet for uploading Organizations and optional Members.
     */
    public function downloadSampleSheet(): StreamedResponse
    {
        $user = auth()->user();
        if (! $this->userCanManageOrganizations($user)) {
            abort(403, 'Unauthorized.');
        }

        $defaultDistrict = District::when($user && ! $user->isGlobalScope() && ! empty($user->authorizedDistrictIds()), function ($q) use ($user) {
            $q->whereIn('id', $user->authorizedDistrictIds());
        })->orderBy('name')->first();

        $sampleDistrict = $defaultDistrict?->name ?? 'Gilgit';

        $spreadsheet = new Spreadsheet();

        // Sheet 1: Organizations
        $orgSheet = $spreadsheet->getActiveSheet();
        $orgSheet->setTitle('Organizations');
        $orgHeaders = [
            'District',
            'Sub Division / Tehsil',
            'UC / MC',
            'Village Name',
            'Organization Name',
            'VO Formed (Yes/No)',
            'Focal Person Name',
            'Focal Person Phone',
            'Members Count',
        ];
        $orgSheet->fromArray($orgHeaders, null, 'A1');
        $orgSheet->fromArray([
            [$sampleDistrict, 'Danyore', 'UC Danyore', 'Chilmish Das', 'Kisan Cooperative Danyore', 'Yes', 'Karim Ullah', '0345-8161101', 15],
            [$sampleDistrict, $sampleDistrict, 'MC ' . $sampleDistrict, 'Jutial', 'Jutial Farmers Association', 'Yes', 'Ali Hassan', '0312-5551234', 22],
            [$sampleDistrict, $sampleDistrict, 'UC Baseen', 'Baseen', '', 'No', '', '', 0],
        ], null, 'A2');

        $orgSheet->getStyle('A1:I1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1B4332']],
        ]);
        foreach (range('A', 'I') as $col) {
            $orgSheet->getColumnDimension($col)->setAutoSize(true);
        }

        // Sheet 2: Members (Optional)
        $memSheet = $spreadsheet->createSheet();
        $memSheet->setTitle('Members');
        $memHeaders = [
            'District',
            'Village Name',
            'Organization Name',
            'Member Name',
            'Father Name',
            'CNIC',
            'Phone',
            'Designation',
            'Is Focal Person (Yes/No)',
        ];
        $memSheet->fromArray($memHeaders, null, 'A1');
        $memSheet->fromArray([
            [$sampleDistrict, 'Chilmish Das', 'Kisan Cooperative Danyore', 'Karim Ullah', 'Aman Ullah', '71101-1234567-1', '0345-8161101', 'President', 'Yes'],
            [$sampleDistrict, 'Chilmish Das', 'Kisan Cooperative Danyore', 'Salman Ali', 'Barkat Ali', '71101-2234567-2', '0312-8161102', 'General Secretary', 'No'],
            [$sampleDistrict, 'Jutial', 'Jutial Farmers Association', 'Ali Hassan', 'Ghulam Hassan', '71101-3234567-3', '0312-5551234', 'Focal Person', 'Yes'],
        ], null, 'A2');

        $memSheet->getStyle('A1:I1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '0F766E']],
        ]);
        foreach (range('A', 'I') as $col) {
            $memSheet->getColumnDimension($col)->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return response()->streamDownload(function () use ($spreadsheet) {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 'alfgb-farmer-organizations-sample.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Import Organizations (and optional Members sheet) from an uploaded Excel/CSV file.
     */
    public function importExcel(Request $request): RedirectResponse
    {
        $user = auth()->user();
        if (! $this->userCanManageOrganizations($user)) {
            abort(403, 'Unauthorized to import organizations.');
        }

        $request->validate([
            'excel_file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        $spreadsheet = IOFactory::load($request->file('excel_file')->getRealPath());
        $orgSheet = $spreadsheet->getSheetByName('Organizations') ?? $spreadsheet->getSheet(0);
        $orgRows = $orgSheet->toArray(null, true, true, false);

        if (count($orgRows) < 2) {
            return back()->with('error', 'The uploaded Excel sheet contains no data rows.');
        }

        $headerMap = $this->mapHeaderIndices($orgRows[0]);
        $created = 0;
        $updated = 0;
        $membersImported = 0;
        $skippedUnauthorized = 0;
        $skippedInvalid = 0;
        $touchedOrgIds = [];

        DB::transaction(function () use (
            $orgRows,
            $headerMap,
            $spreadsheet,
            $user,
            &$created,
            &$updated,
            &$membersImported,
            &$skippedUnauthorized,
            &$skippedInvalid,
            &$touchedOrgIds
        ) {
            for ($i = 1; $i < count($orgRows); $i++) {
                $row = $orgRows[$i];
                $districtRaw = $this->cellVal($row, $headerMap, ['district', 'district_name']);
                $villageRaw = $this->cellVal($row, $headerMap, ['village_name', 'village', 'name_of_village']);

                if ($districtRaw === '' && $villageRaw === '') {
                    continue; // blank row
                }
                if ($districtRaw === '' || $villageRaw === '') {
                    $skippedInvalid++;
                    continue;
                }

                $district = $this->resolveDistrictByName($districtRaw);
                if (! $district || ! $this->userCanAccessDistrict($user, $district->id)) {
                    $skippedUnauthorized++;
                    continue;
                }

                $subDiv = $this->cellVal($row, $headerMap, ['sub_division_tehsil', 'sub_division', 'tehsil']);
                $ucMc = $this->cellVal($row, $headerMap, ['uc_mc', 'uc', 'union_council']);
                $orgName = $this->cellVal($row, $headerMap, ['organization_name', 'organization', 'vo_name']);
                $voFormedRaw = strtolower($this->cellVal($row, $headerMap, ['vo_formed_yes_no', 'vo_formed', 'is_vo_formed']));
                $fpName = $this->cellVal($row, $headerMap, ['focal_person_name', 'focal_person']);
                $fpPhone = $this->cellVal($row, $headerMap, ['focal_person_phone', 'phone', 'contact']);
                $membersCountRaw = $this->cellVal($row, $headerMap, ['members_count', 'no_of_members', 'members']);

                $isFormed = match (true) {
                    in_array($voFormedRaw, ['no', '0', 'false', 'n'], true) => false,
                    in_array($voFormedRaw, ['yes', '1', 'true', 'y'], true) => true,
                    default => ($orgName !== '' && strtolower($orgName) !== 'not formed yet'),
                };

                $membersCount = is_numeric($membersCountRaw) ? max(0, (int) $membersCountRaw) : 0;
                $fpRaw = trim($fpName . ' ' . $fpPhone);

                $existing = FarmerOrganization::where('district_id', $district->id)
                    ->whereRaw('LOWER(TRIM(village_name)) = ?', [strtolower($villageRaw)])
                    ->when($orgName !== '', fn ($q) => $q->whereRaw('LOWER(TRIM(COALESCE(organization_name, ""))) = ?', [strtolower($orgName)]))
                    ->first();

                $payload = [
                    'district_id' => $district->id,
                    'sheet_code' => FarmerOrganization::resolveSheetCode($district->name),
                    'division_name' => FarmerOrganization::resolveDivisionName($district->name),
                    'district_name' => $district->name,
                    'sub_division' => $subDiv ?: null,
                    'uc_mc' => $ucMc ?: null,
                    'village_name' => $villageRaw,
                    'organization_name' => $isFormed && $orgName !== '' ? $orgName : null,
                    'is_vo_formed' => $isFormed,
                    'focal_person_name' => $fpName ?: null,
                    'focal_person_phone' => $fpPhone ?: null,
                    'focal_person_raw' => $fpRaw ?: null,
                    'members_count' => $membersCount,
                    'is_active' => true,
                    'updated_by' => $user->id,
                ];

                if ($existing) {
                    $existing->update($payload);
                    $updated++;
                    $touchedOrgIds[$existing->id] = true;
                } else {
                    $payload['created_by'] = $user->id;
                    $newOrg = FarmerOrganization::create($payload);
                    $created++;
                    $touchedOrgIds[$newOrg->id] = true;
                }
            }

            // Process optional Sheet 2: Members
            $memSheet = $spreadsheet->getSheetByName('Members');
            if ($memSheet) {
                $memRows = $memSheet->toArray(null, true, true, false);
                if (count($memRows) >= 2) {
                    $memHeaderMap = $this->mapHeaderIndices($memRows[0]);
                    $orgsWithNewMembers = [];

                    for ($j = 1; $j < count($memRows); $j++) {
                        $mRow = $memRows[$j];
                        $mDistRaw = $this->cellVal($mRow, $memHeaderMap, ['district', 'district_name']);
                        $mVillageRaw = $this->cellVal($mRow, $memHeaderMap, ['village_name', 'village']);
                        $mOrgRaw = $this->cellVal($mRow, $memHeaderMap, ['organization_name', 'organization']);
                        $mName = $this->cellVal($mRow, $memHeaderMap, ['member_name', 'name', 'full_name']);

                        if ($mName === '' || $mDistRaw === '' || $mVillageRaw === '') {
                            continue;
                        }

                        $district = $this->resolveDistrictByName($mDistRaw);
                        if (! $district || ! $this->userCanAccessDistrict($user, $district->id)) {
                            continue;
                        }

                        $targetOrg = FarmerOrganization::where('district_id', $district->id)
                            ->whereRaw('LOWER(TRIM(village_name)) = ?', [strtolower($mVillageRaw)])
                            ->when($mOrgRaw !== '', fn ($q) => $q->whereRaw('LOWER(TRIM(COALESCE(organization_name, ""))) = ?', [strtolower($mOrgRaw)]))
                            ->first();

                        if (! $targetOrg) {
                            continue;
                        }

                        $mFather = $this->cellVal($mRow, $memHeaderMap, ['father_name', 'father']);
                        $mCnic = preg_replace('/\D+/', '', $this->cellVal($mRow, $memHeaderMap, ['cnic']));
                        $mPhone = $this->cellVal($mRow, $memHeaderMap, ['phone', 'mobile']);
                        $mDesignation = $this->cellVal($mRow, $memHeaderMap, ['designation', 'role']);
                        $mIsFocalRaw = strtolower($this->cellVal($mRow, $memHeaderMap, ['is_focal_person_yes_no', 'is_focal_person', 'focal_person']));
                        $mIsFocal = in_array($mIsFocalRaw, ['yes', '1', 'true', 'y'], true);

                        FarmerOrganizationMember::updateOrCreate(
                            [
                                'farmer_organization_id' => $targetOrg->id,
                                'member_name' => $mName,
                                'cnic' => $mCnic !== '' ? $mCnic : null,
                            ],
                            [
                                'father_name' => $mFather ?: null,
                                'phone' => $mPhone ?: null,
                                'designation' => $mDesignation ?: null,
                                'is_focal_person' => $mIsFocal,
                            ]
                        );

                        $membersImported++;
                        $orgsWithNewMembers[$targetOrg->id] = $targetOrg;
                    }

                    foreach ($orgsWithNewMembers as $orgModel) {
                        $actualCount = $orgModel->members()->count();
                        if ($actualCount > (int) $orgModel->members_count) {
                            $orgModel->update(['members_count' => $actualCount]);
                        }
                    }
                }
            }
        });

        AccessAuditLog::log('farmer_organizations_excel_imported', FarmerOrganization::class, null, [
            'created' => $created,
            'updated' => $updated,
            'members_imported' => $membersImported,
            'skipped_unauthorized' => $skippedUnauthorized,
            'skipped_invalid' => $skippedInvalid,
        ]);

        if ($created === 0 && $updated === 0 && $membersImported === 0) {
            return back()->with('error', "No organization rows were imported. (Skipped {$skippedUnauthorized} out-of-scope district row(s), {$skippedInvalid} incomplete row(s)).");
        }

        $msg = "Excel import completed: {$created} organization(s) created, {$updated} updated";
        if ($membersImported > 0) {
            $msg .= ", {$membersImported} member(s) imported";
        }
        $msg .= '.';
        if ($skippedUnauthorized > 0 || $skippedInvalid > 0) {
            $msg .= " Skipped: {$skippedUnauthorized} unauthorized district row(s), {$skippedInvalid} invalid row(s).";
        }

        return back()->with('success', $msg);
    }

    private function userCanManageOrganizations(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->hasAnyRole(['Super Admin', 'District Deputy Director', 'District Officer'])
            || $user->can('pages.organizations');
    }

    private function userCanAccessDistrict(?User $user, ?int $districtId): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->isGlobalScope() || $user->hasRole('Super Admin')) {
            return true;
        }

        if (! $districtId) {
            return false;
        }

        $authorized = $user->authorizedDistrictIds();

        return empty($authorized) || in_array((int) $districtId, $authorized, true);
    }

    private function resolveDistrictByName(string $name): ?District
    {
        $clean = trim($name);
        if ($clean === '') {
            return null;
        }

        return District::whereRaw('LOWER(TRIM(name)) = ?', [strtolower($clean)])->first();
    }

    private function syncMembersForOrganization(FarmerOrganization $org, array $rawMembers, ?int $explicitCount): void
    {
        $validRows = [];
        foreach ($rawMembers as $m) {
            if (! is_array($m)) {
                continue;
            }
            $name = trim((string) ($m['member_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $validRows[] = [
                'member_name' => $name,
                'father_name' => trim((string) ($m['father_name'] ?? '')) ?: null,
                'cnic' => preg_replace('/\D+/', '', (string) ($m['cnic'] ?? '')) ?: null,
                'phone' => trim((string) ($m['phone'] ?? '')) ?: null,
                'designation' => trim((string) ($m['designation'] ?? '')) ?: null,
                'is_focal_person' => ! empty($m['is_focal_person']),
            ];
        }

        $org->members()->delete();
        foreach ($validRows as $row) {
            $org->members()->create($row);
        }

        $finalCount = count($validRows) > 0
            ? max(count($validRows), (int) ($explicitCount ?? 0))
            : max(0, (int) ($explicitCount ?? $org->members_count ?? 0));

        if ((int) $org->members_count !== $finalCount) {
            $org->update(['members_count' => $finalCount]);
        }
    }

    private function mapHeaderIndices(array $headerRow): array
    {
        $map = [];
        foreach ($headerRow as $idx => $val) {
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim((string) $val))), '_');
            if ($slug !== '') {
                $map[$slug] = $idx;
            }
        }

        return $map;
    }

    private function cellVal(array $row, array $headerMap, array $aliases): string
    {
        foreach ($aliases as $alias) {
            if (array_key_exists($alias, $headerMap)) {
                return trim((string) ($row[$headerMap[$alias]] ?? ''));
            }
        }

        return '';
    }
}
