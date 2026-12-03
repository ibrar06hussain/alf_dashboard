<?php

namespace App\Console\Commands;

use App\Models\Bill;
use App\Services\WheatSeedMisService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcilePendingWheatBillsCommand extends Command
{
    protected $signature = 'gbpay:reconcile-pending-wheat-bills {--dry-run : Preview mismatched pending bills without updating}';

    protected $description = 'Reconcile pending Wheat Seed GBPay bills where bill_amount does not match bags * district_rate * 50%.';

    public function handle(WheatSeedMisService $misService): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $pendingBills = Bill::query()
            ->where('status', 'pending')
            ->with(['application.scheme', 'application.district', 'application.applicant'])
            ->whereHas('application.scheme', function ($q) {
                $q->where('id', WheatSeedMisService::SCHEME_ID)
                    ->orWhere('slug', WheatSeedMisService::SCHEME_SLUG)
                    ->orWhereRaw('LOWER(title) LIKE ?', ['%wheat%']);
            })
            ->orderBy('bill_id')
            ->get();

        $mismatched = 0;
        $updated = 0;

        foreach ($pendingBills as $bill) {
            $app = $bill->application;
            if (! $app || $app->isRejected() || $app->isChallanPaid()) {
                continue;
            }

            $breakdown = $app->getChallanBreakdown();
            $expected = (int) ceil((float) ($breakdown['final_bill'] ?? 0));
            $current = (int) $bill->bill_amount;

            if ($expected <= 0 || $current === $expected) {
                continue;
            }

            $mismatched++;
            $this->line(sprintf(
                'Bill #%d (PSID: %s | App: %s): current Rs. %s -> expected Rs. %s (%s bags @ Rs. %s)',
                $bill->bill_id,
                $bill->psid,
                $app->application_no,
                number_format($current),
                number_format($expected),
                $breakdown['approved_bags'] ?? 1,
                number_format((int) ($breakdown['cost_of_1_bag'] ?? 0))
            ));

            if (! $dryRun) {
                DB::transaction(function () use ($bill, $app, $expected, $breakdown) {
                    $challanData = is_array($bill->challan_data) ? $bill->challan_data : [];
                    $challanData['approved_bags'] = $breakdown['approved_bags'] ?? ($challanData['approved_bags'] ?? 1);
                    $challanData['applicant_name'] = $app->applicant?->full_name ?? ($challanData['applicant_name'] ?? 'Applicant');
                    $challanData['applicant_phone'] = $app->applicant?->phone ?? ($challanData['applicant_phone'] ?? '');

                    $bill->update([
                        'bill_amount' => $expected,
                        'challan_data' => $challanData,
                    ]);

                    $app->challan_amount = $expected;
                    $app->saveQuietly();
                });

                $updated++;
            }
        }

        if ($dryRun) {
            $this->info("Dry run complete. Found {$mismatched} mismatched pending Wheat bill(s).");
        } else {
            $this->info("Reconciliation complete. Updated {$updated} mismatched pending Wheat bill(s).");
        }

        return self::SUCCESS;
    }
}
