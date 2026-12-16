@extends('layouts.admin')

@php
    $isFieldOfficer = auth()->user()->hasRole('Field Officer') && !auth()->user()->hasRole('Super Admin');
    $isCompletedView = request('view') === 'completed';
    $activeTab = $activeTab ?? 'active';
    $tabCounts = $tabCounts ?? ['active' => 0, 'overdue' => 0, 'rejected' => 0];
    $canRefuseOverdue = auth()->user()->hasAnyRole(['District Deputy Director', 'District Officer', 'Director Agriculture', 'Director Livestock', 'Director Fisheries']);
    $todayStr = now()->toDateString();
    $pageTitle = $isFieldOfficer 
        ? ($isCompletedView ? 'Completed Verifications' : 'Assigned Applications (Pending)') 
        : 'Applications';
    $pageSubtitle = $isFieldOfficer 
        ? ($isCompletedView ? 'Applications where you have completed field verification and submitted findings.' : 'Applications assigned to you by the Deputy Director awaiting field verification.') 
        : 'Review, filter, and track applications across schemes and districts.';
    $pageIcon = $isFieldOfficer 
        ? ($isCompletedView ? 'fa-solid fa-circle-check text-success' : 'fa-solid fa-list-check text-primary') 
        : 'fa-solid fa-folder';
@endphp

@section('title', $pageTitle)

@section('content')
@include('admin.partials.page-hero', [
    'title' => $pageTitle,
    'subtitle' => $pageSubtitle,
    'icon' => $pageIcon,
    'actions' => [
        ['label' => 'Export Excel', 'url' => route('admin.applications.export', array_merge(request()->query(), ['format' => 'xlsx'])), 'class' => 'btn btn-success'],
        ['label' => 'Export CSV', 'url' => route('admin.applications.export', array_merge(request()->query(), ['format' => 'csv'])), 'class' => 'btn btn-info text-white'],
        ['label' => 'Export PDF', 'url' => route('admin.applications.export', array_merge(request()->query(), ['format' => 'pdf'])), 'class' => 'btn btn-danger'],
    ],
])

@include('admin.partials.stats', ['stats' => $pageStats])

@if($isFieldOfficer)
    <div class="d-flex flex-wrap gap-2 mb-3">
        <a href="{{ route('admin.applications.index') }}" class="btn {{ ! $isCompletedView ? 'btn-primary shadow-sm fw-bold' : 'btn-outline-secondary' }}">
            <i class="fa-solid fa-clock-rotate-left me-1"></i> Pending Verification Queue
            @if(isset($pendingCount))
                <span class="badge {{ ! $isCompletedView ? 'bg-light text-primary' : 'bg-secondary' }} ms-1">{{ $pendingCount }}</span>
            @endif
        </a>
        <a href="{{ route('admin.applications.index', ['view' => 'completed']) }}" class="btn {{ $isCompletedView ? 'btn-success shadow-sm fw-bold' : 'btn-outline-secondary' }}">
            <i class="fa-solid fa-circle-check me-1"></i> Completed Verifications
            @if(isset($completedCount))
                <span class="badge {{ $isCompletedView ? 'bg-light text-success' : 'bg-secondary' }} ms-1">{{ $completedCount }}</span>
            @endif
        </a>
    </div>
@else
    @php
        $baseTabQuery = request()->except(['tab', 'page', 'status']);
    @endphp
    <div class="d-flex flex-wrap gap-2 mb-3">
        <a href="{{ route('admin.applications.index', array_merge($baseTabQuery, ['tab' => 'active'])) }}"
           class="btn {{ $activeTab === 'active' ? 'btn-primary shadow-sm fw-bold' : 'btn-outline-secondary' }}">
            <i class="fa-solid fa-folder-open me-1"></i> Active Applications
            <span class="badge {{ $activeTab === 'active' ? 'bg-light text-primary' : 'bg-secondary' }} ms-1">{{ $tabCounts['active'] }}</span>
        </a>
        <a href="{{ route('admin.applications.index', array_merge($baseTabQuery, ['tab' => 'overdue'])) }}"
           class="btn {{ $activeTab === 'overdue' ? 'btn-danger shadow-sm fw-bold' : 'btn-outline-danger' }}">
            <i class="fa-solid fa-hourglass-end me-1"></i> Overdue Challan Deadlines
            <span class="badge {{ $activeTab === 'overdue' ? 'bg-light text-danger' : 'bg-danger text-white' }} ms-1">{{ $tabCounts['overdue'] }}</span>
        </a>
        <a href="{{ route('admin.applications.index', array_merge($baseTabQuery, ['tab' => 'rejected'])) }}"
           class="btn {{ $activeTab === 'rejected' ? 'btn-dark shadow-sm fw-bold' : 'btn-outline-dark' }}">
            <i class="fa-solid fa-ban me-1"></i> Rejected Applications
            <span class="badge {{ $activeTab === 'rejected' ? 'bg-light text-dark' : 'bg-dark text-white' }} ms-1">{{ $tabCounts['rejected'] }}</span>
        </a>
    </div>
@endif

<div class="card alf-panel mb-3">
    <div class="card-body">
        <form method="GET" class="alf-filters mb-3">
            @if($isCompletedView)
                <input type="hidden" name="view" value="completed">
            @endif
            @if(! $isFieldOfficer)
                <input type="hidden" name="tab" value="{{ $activeTab }}">
            @endif
            {{-- Row 1: Primary Filters --}}
            <div class="row g-2 mb-2">
                <div class="col-md-3">
                    <label class="form-label small text-muted mb-1 fw-semibold">Search Applicant / App No</label>
                    <input type="text" name="q" class="form-control form-control-sm" value="{{ request('q') }}" placeholder="App no / Name / CNIC / Phone / Village">
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1 fw-semibold">Application Status</label>
                    <select name="status" class="form-select form-select-sm">
                        <option value="">All statuses</option>
                        @foreach($statuses as $key => $label)
                            <option value="{{ $key }}" @selected(request('status') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1 fw-semibold">Department</label>
                    <select name="department_id" class="form-select form-select-sm">
                        <option value="">All departments</option>
                        @foreach($departments as $department)
                            <option value="{{ $department->id }}" @selected(request('department_id') == $department->id)>{{ $department->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1 fw-semibold">District</label>
                    <select name="district_id" class="form-select form-select-sm">
                        <option value="">All districts</option>
                        @foreach($districts as $district)
                            <option value="{{ $district->id }}" @selected(request('district_id') == $district->id)>{{ $district->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label small text-muted mb-1 fw-semibold">Scheme</label>
                    <select name="scheme_id" class="form-select form-select-sm">
                        <option value="">All schemes</option>
                        @foreach($schemes as $scheme)
                            <option value="{{ $scheme->id }}" @selected(request('scheme_id') == $scheme->id)>{{ $scheme->title }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            {{-- Row 2: Land & Seed Bags Filter Options --}}
            <div class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1 fw-semibold">Min Land (Kanals)</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light text-muted"><i class="fa-solid fa-ruler-combined"></i></span>
                        <input type="number" step="any" min="0" name="min_land" class="form-control" value="{{ request('min_land') }}" placeholder="e.g. 10">
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1 fw-semibold">Max Land (Kanals)</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light text-muted"><i class="fa-solid fa-ruler"></i></span>
                        <input type="number" step="any" min="0" name="max_land" class="form-control" value="{{ request('max_land') }}" placeholder="e.g. 40">
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1 fw-semibold">Min Bags Required</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light text-muted"><i class="fa-solid fa-wheat-awn"></i></span>
                        <input type="number" min="1" name="min_bags" class="form-control" value="{{ request('min_bags') }}" placeholder="e.g. 2">
                    </div>
                </div>
                <div class="col-md-2">
                    <label class="form-label small text-muted mb-1 fw-semibold">Max Bags Required</label>
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-light text-muted"><i class="fa-solid fa-wheat-awn"></i></span>
                        <input type="number" min="1" name="max_bags" class="form-control" value="{{ request('max_bags') }}" placeholder="e.g. 10">
                    </div>
                </div>
                <div class="col-md-4 d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-primary flex-fill">
                        <i class="fa-solid fa-filter me-1"></i> Apply Filters
                    </button>
                    @if(request()->hasAny(['q', 'status', 'department_id', 'district_id', 'scheme_id', 'min_land', 'max_land', 'min_bags', 'max_bags']))
                        <a href="{{ route('admin.applications.index', $isCompletedView ? ['view' => 'completed'] : ['tab' => $activeTab]) }}" class="btn btn-sm btn-outline-secondary" title="Reset all filters">
                            <i class="fa-solid fa-rotate-left me-1"></i> Reset
                        </a>
                    @endif
                </div>
            </div>
        </form>

        @if(! $isFieldOfficer && $activeTab === 'overdue' && $canRefuseOverdue && $applications->isNotEmpty())
            <form method="POST" action="{{ route('admin.applications.bulk-reject-overdue') }}" id="bulk-refuse-overdue-form" class="alert alert-danger d-flex flex-wrap align-items-center justify-content-between gap-2 py-2 mb-3">
                @csrf
                <div class="small fw-semibold">
                    <i class="fa-solid fa-triangle-exclamation me-1"></i>
                    Select overdue unpaid applications below to refuse them and release their reserved district quota.
                </div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <input type="text" name="rejection_reason" class="form-control form-control-sm" style="width: 280px;"
                           value="Challan upload / payment deadline expired." required placeholder="Refusal reason...">
                    <button type="submit" class="btn btn-sm btn-danger fw-bold"
                            onclick="return confirm('Refuse all selected overdue applications? Reserved quota will be released and pending GBPay bills cancelled.');">
                        <i class="fa-solid fa-ban me-1"></i> Refuse Selected (<span id="overdue-selected-count">0</span>)
                    </button>
                </div>
            </form>
        @endif

        <div class="table-responsive">
            <table class="table alf-table align-middle">
                <thead>
                <tr>
                    @if(! $isFieldOfficer && $activeTab === 'overdue' && $canRefuseOverdue)
                        <th style="width: 36px;">
                            <input type="checkbox" class="form-check-input" id="select-all-overdue" title="Select all overdue">
                        </th>
                    @endif
                    <th>App No</th>
                    <th>Applicant</th>
                    <th>Scheme</th>
                    <th>Department</th>
                    <th>District</th>
                    <th class="text-end">Available Land</th>
                    <th class="text-center">Bags Required</th>
                    <th>Status / Deadline</th>
                    @if(! $isFieldOfficer && $activeTab === 'rejected')
                        <th>Rejection Reason</th>
                    @endif
                    <th>Submitted</th>
                    <th class="text-center">Action</th>
                </tr>
                </thead>
                <tbody>
                @forelse($applications as $application)
                    @php
                        $land = $application->getAvailableLandKanals();
                        $bags = $application->getBagsRequired();
                        $stage = $application->current_stage ?: $application->status;
                        $isOverdueChallan = ! $application->isRejected()
                            && in_array($stage, [\App\Models\Application::STAGE_CHALLAN_ISSUED, \App\Models\Application::STAGE_DORMANT], true)
                            && $application->challan_due_date !== null
                            && $application->challan_due_date->format('Y-m-d') < $todayStr
                            && $application->challan_paid_at === null
                            && $application->payment_verified_at === null
                            && empty($application->payment_receipt_path);
                        $overdueDays = $isOverdueChallan
                            ? (int) $application->challan_due_date->diffInDays(\Carbon\Carbon::parse($todayStr))
                            : 0;
                    @endphp
                    <tr class="{{ $isOverdueChallan ? 'table-danger' : '' }}">
                        @if(! $isFieldOfficer && $activeTab === 'overdue' && $canRefuseOverdue)
                            <td>
                                <input type="checkbox" form="bulk-refuse-overdue-form" name="application_ids[]" value="{{ $application->id }}" class="form-check-input overdue-checkbox">
                            </td>
                        @endif
                        <td><strong>{{ $application->application_no }}</strong></td>
                        <td>
                            <div class="fw-semibold">{{ $application->applicant?->full_name ?? '—' }}</div>
                            <div class="text-muted small">
                                <i class="fa-regular fa-id-card me-1"></i>{{ $application->applicant?->cnic ?? '—' }}
                            </div>
                        </td>
                        <td>{{ $application->scheme?->title ?? '—' }}</td>
                        <td>
                            <span class="badge bg-light text-dark border">
                                {{ $application->scheme?->department?->name ?? '—' }}
                            </span>
                        </td>
                        <td>
                            <div class="fw-semibold">{{ $application->district?->name ?? '—' }}</div>
                            @if($application->applicant?->tehsil)
                                <div class="text-muted small">
                                    {{ $application->applicant->tehsil }}@if($application->applicant?->village) · {{ $application->applicant->village }}@endif
                                </div>
                            @endif
                        </td>
                        <td class="text-end">
                            @if($land !== null)
                                <span class="fw-bold text-dark">{{ number_format($land, 1) }}</span>
                                <span class="text-muted small">Kanals</span>
                            @else
                                <span class="text-muted opacity-50">—</span>
                            @endif
                        </td>
                        <td class="text-center">
                            @if($bags !== null)
                                <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">
                                    <i class="fa-solid fa-wheat-awn me-1"></i>{{ $bags }} bags
                                </span>
                            @else
                                <span class="text-muted opacity-50">—</span>
                            @endif
                        </td>
                        <td>
                            <span class="alf-badge {{ $application->isRejected() ? 'bg-danger text-white' : 'alf-badge--slate' }}">
                                {{ $application->statusLabel() }}
                            </span>
                            @if($isOverdueChallan)
                                <div class="mt-1">
                                    <span class="badge bg-danger text-white">
                                        <i class="fa-solid fa-clock-rotate-left me-1"></i>
                                        Overdue by {{ $overdueDays }} day(s) (Due: {{ $application->challan_due_date->format('d M Y') }})
                                    </span>
                                </div>
                            @endif
                        </td>
                        @if(! $isFieldOfficer && $activeTab === 'rejected')
                            <td class="small text-danger" style="max-width: 240px;">
                                {{ $application->rejection_reason ?: '—' }}
                            </td>
                        @endif
                        <td>
                            <span class="small text-muted">
                                {{ $application->submitted_at?->format('d M Y') ?: $application->created_at?->format('d M Y') }}
                            </span>
                        </td>
                        <td class="text-center text-nowrap">
                            <a href="{{ route('admin.applications.show', $application) }}" class="btn btn-sm {{ $isCompletedView ? 'btn-outline-primary' : 'btn-primary' }}">
                                {{ $isCompletedView ? 'View' : 'Review' }}
                            </a>
                            @if($isOverdueChallan && $canRefuseOverdue)
                                <button type="button"
                                        class="btn btn-sm btn-danger ms-1 js-quick-refuse-btn"
                                        data-app-no="{{ $application->application_no }}"
                                        data-action="{{ route('admin.applications.status', $application) }}"
                                        title="Refuse / Reject overdue application & release quota">
                                    <i class="fa-solid fa-ban me-1"></i> Refuse
                                </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="12">
                            <div class="alf-empty py-4 text-center text-muted">
                                <i class="fa-regular fa-folder-open fa-2x mb-2 d-block opacity-50"></i>
                                @if($isFieldOfficer)
                                    {{ $isCompletedView ? 'No completed verifications found.' : 'No pending assigned applications in your queue.' }}
                                @elseif($activeTab === 'overdue')
                                    No applications with expired challan deadlines found.
                                @elseif($activeTab === 'rejected')
                                    No rejected applications found.
                                @else
                                    No applications found matching the selected filters.
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $applications->links() }}</div>
    </div>
</div>

@if(! $isFieldOfficer && $canRefuseOverdue)
    {{-- Quick Refuse Overdue Application Modal --}}
    <div class="modal fade" id="quickRefuseModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form method="POST" id="quick-refuse-form" class="modal-content">
                @csrf
                <input type="hidden" name="status" value="rejected">
                <div class="modal-header bg-danger text-white">
                    <h6 class="modal-title fw-bold">
                        <i class="fa-solid fa-ban me-1"></i> Refuse Overdue Application: <span id="quick-refuse-app-no"></span>
                    </h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="small text-muted mb-2">
                        Refusing this application will cancel its unpaid challan &amp; PSID and immediately release its reserved district quota.
                    </p>
                    <label class="form-label small fw-bold">Reason for Refusal / Rejection <span class="text-danger">*</span></label>
                    <textarea name="rejection_reason" rows="3" class="form-control form-control-sm" required>Challan upload / payment deadline expired.</textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-danger fw-bold">Confirm Refusal &amp; Release Quota</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', function () {
        const selectAll = document.getElementById('select-all-overdue');
        const checkboxes = Array.from(document.querySelectorAll('.overdue-checkbox'));
        const countSpan = document.getElementById('overdue-selected-count');

        function updateOverdueCount() {
            if (countSpan) {
                countSpan.textContent = checkboxes.filter(cb => cb.checked).length;
            }
        }

        if (selectAll) {
            selectAll.addEventListener('change', function () {
                checkboxes.forEach(cb => { cb.checked = selectAll.checked; });
                updateOverdueCount();
            });
        }

        checkboxes.forEach(cb => cb.addEventListener('change', updateOverdueCount));

        document.querySelectorAll('.js-quick-refuse-btn').forEach(btn => {
            btn.addEventListener('click', function () {
                const form = document.getElementById('quick-refuse-form');
                const appNoEl = document.getElementById('quick-refuse-app-no');
                if (form) form.action = btn.dataset.action;
                if (appNoEl) appNoEl.textContent = btn.dataset.appNo;
                const modalEl = document.getElementById('quickRefuseModal');
                if (modalEl && window.bootstrap) {
                    new window.bootstrap.Modal(modalEl).show();
                }
            });
        });
    });
    </script>
@endif
@endsection
