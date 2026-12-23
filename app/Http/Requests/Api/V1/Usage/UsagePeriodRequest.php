<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Usage;

use App\Data\Usage\UsagePeriodData;
use App\Services\Usage\UsagePolicy;
use App\Support\Usage\UsageDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** A period of WIB days. Who may read is each route's own rule. */
abstract class UsagePeriodRequest extends FormRequest
{
    private const DATE_RULE = 'date_format:Y-m-d';

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            /**
             * First WIB day, `YYYY-MM-DD`. Default: 29 days before `to`, or the oldest day kept if that is later. Not
             * older than the retention (`usage_metering.retention_months` in `GET app/pilot-limits`).
             */
            'from' => ['sometimes', 'string', self::DATE_RULE],
            /** Last WIB day, included, at most 91 days after `from`. Default and latest: today. */
            'to' => ['sometimes', 'string', self::DATE_RULE],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $now = CarbonImmutable::now();
            $period = $this->period();
            $oldest = self::oldestDay();

            if ($period->to->date > UsageDay::containing($now)->date) {
                $validator->errors()->add('to', 'Tanggal akhir tidak boleh setelah hari ini (WIB).');
            } elseif ($period->to->date < $oldest->date) {
                $validator->errors()->add('to', "Pemakaian hanya disimpan sejak {$oldest->date}.");
            } elseif ($period->from->date > $period->to->date) {
                $validator->errors()->add('from', 'Tanggal awal tidak boleh setelah tanggal akhir.');
            } elseif ($period->from->addDays(UsagePolicy::MAX_PERIOD_DAYS)->date <= $period->to->date) {
                $validator->errors()->add('to', 'Rentang paling panjang '.UsagePolicy::MAX_PERIOD_DAYS.' hari.');
            } elseif ($period->from->date < $oldest->date) {
                $validator->errors()->add('from', "Pemakaian hanya disimpan sejak {$oldest->date}.");
            }
        }];
    }

    public function period(): UsagePeriodData
    {
        $to = $this->filled('to')
            ? UsageDay::fromDate($this->string('to')->toString())
            : UsageDay::containing(CarbonImmutable::now());

        if ($this->filled('from')) {
            return new UsagePeriodData(UsageDay::fromDate($this->string('from')->toString()), $to);
        }

        $from = $to->addDays(1 - UsagePolicy::DEFAULT_PERIOD_DAYS);
        $oldest = self::oldestDay();

        return new UsagePeriodData($from->date < $oldest->date ? $oldest : $from, $to);
    }

    private static function oldestDay(): UsageDay
    {
        return app(UsagePolicy::class)->oldestKeptDay(CarbonImmutable::now());
    }
}
