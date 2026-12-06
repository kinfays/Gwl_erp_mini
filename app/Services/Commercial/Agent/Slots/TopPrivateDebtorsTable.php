<?php

namespace App\Services\Commercial\Agent\Slots;

use App\Models\User;
use App\Services\Agent\Reports\Mask;
use App\Services\Commercial\Agent\Tools\CommercialTool;
use App\Services\Commercial\Agent\Tools\GetMyScope;
use App\Services\Commercial\ArrearsAgeService;
use App\Services\Commercial\CommercialScope;
use App\Services\Commercial\Vocabulary;

/**
 * `table.top_private_debtors`: the largest Private debtors of one month (ArrearsAgeService::exportRows(), list `top20`, the
 * Debtors screen's own query through CommercialScope::customers()). Needs commercial.view_customers. The rows go into the FILE
 * only: the model is told the row count, never a row. Without commercial.view_customer_details a debtor is written as initials
 * and the last 4 digits of the account (Agent\Reports\Mask). At most gwl.commercial_agent_debtor_rows_max rows (and never more
 * than the screen's top 20).
 */
class TopPrivateDebtorsTable extends CommercialSlot
{
    public const DETAILS_PERMISSION = 'commercial.view_customer_details';

    public function __construct(CommercialScope $scope, GetMyScope $place, protected ArrearsAgeService $arrears)
    {
        parent::__construct($scope, $place);
    }

    public static function cap(): int
    {
        return max(1, min(20, (int) config('gwl.commercial_agent_debtor_rows_max', 10)));
    }

    public function name(): string
    {
        return 'table.top_private_debtors';
    }

    public function description(): string
    {
        return 'A table of the largest Private debtors of one month (account, name, route, category, amount owed, days since payment), at most '.self::cap().' rows (argument n). Customer details go into the file only; you are told the row count.';
    }

    public function availableTo(User $user): bool
    {
        return $this->scope->seesCustomers($user);
    }

    public function argumentSchema(): array
    {
        return $this->placeSchema(segment: false) + ['n' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::cap()]];
    }

    public function rules(): array
    {
        return $this->placeRules(segment: false) + ['n' => ['nullable', 'integer', 'min:1', 'max:'.self::cap()]];
    }

    public function resolve(User $user, array $arguments): array
    {
        abort_unless($this->scope->seesCustomers($user), 403);
        [$district, $where] = $this->locate($user, $arguments);
        $title = 'Largest Private debtors: '.$this->about($district, $where);

        if (! $where['month']) {
            return $this->nothing($title, $where);
        }

        $n = min(self::cap(), (int) ($arguments['n'] ?? self::cap()));
        $found = $this->arrears->exportRows($user, $where['month'], Vocabulary::PRIVATE, $district?->id, 'top20', '', 20, $where['region_id']);
        $details = $this->scope->can($user, self::DETAILS_PERMISSION);
        $districts = $this->scope->districts($user)->pluck('district_name', 'id')->all();
        $rows = [];

        foreach (array_slice($found['rows'], 0, $n) as $row) {
            $rows[] = [
                $details ? $row['account_no'] : Mask::account($row['account_no']),
                $details ? $row['account_name'] : Mask::name($row['account_name']),
                trim(($districts[$row['district_id']] ?? '').' '.$row['route_code']),
                $row['category_label'],
                CommercialTool::money($row['balance']),
                $row['days'] === null ? 'no payment on record' : number_format($row['days']).' days',
            ];
        }

        return [
            'title' => $title,
            'kind' => 'table',
            'columns' => ['Account', 'Name', 'Route', 'Category', 'Owed (GH¢)', 'Since last payment'],
            'rows' => $rows,
            'notes' => array_filter([
                $where['note'],
                $details ? null : 'Names are shown as initials and accounts by their last 4 digits.',
            ]),
            'personal' => $rows !== [],
            'row_count' => count($rows),
        ];
    }
}
