<?php

namespace Tests\Support\Commercial;

use App\Services\Commercial\BillingUploadService;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Writes a small Detailed Billing Report that mimics the real layout (docs/23-module-commercial.md section 4): one sheet named
 * rptBillingDetails_ExP, a title row, the two-line filter cell, then per route a group row ("AMASAMAN 4601"), a column-header
 * row starting "Account #", the customer rows and a "Customer Count: 1,089" subtotal row. Columns are laid out with a blank
 * spacer column after every third header, so the reader must map them by NAME.
 *
 *     BillingWorkbook::make()->route('AMASAMAN', '4601', [BillingWorkbook::customer('100000000001'), ...])->write($path);
 */
class BillingWorkbook
{
    public string $period = 'July-2026 - July-2026';

    public string $region = 'ACCRA WEST';

    public string $sheet = 'rptBillingDetails_ExP';

    /** @var list<array{district: string, code: string, customers: list<array>, subtotal: array}> */
    public array $routes = [];

    /** @var list<array{after: int, cells: array<int, mixed>}> extra rows */
    public array $extra = [];

    public bool $grandTotal = false;

    /** Write the billing system's "Document map" sheet FIRST, as the real export does. */
    public bool $documentMap = false;

    public static function make(): self
    {
        return new self;
    }

    public function period(string $period): self
    {
        $this->period = $period;

        return $this;
    }

    public function region(string $region): self
    {
        $this->region = $region;

        return $this;
    }

    /** @param list<array> $customers */
    public function route(string $district, string $code, array $customers, array $subtotal = []): self
    {
        $this->routes[] = ['district' => $district, 'code' => $code, 'customers' => $customers, 'subtotal' => $subtotal];

        return $this;
    }

    public function withDocumentMap(): self
    {
        $this->documentMap = true;

        return $this;
    }

    public function withGrandTotal(): self
    {
        $this->grandTotal = true;

        return $this;
    }

    /**
     * One customer row (all 27 values). Month Total defaults to the sum of the charges and Balance Due to
     * previous balance + month total - paid.
     */
    public static function customer(string $account, array $overrides = []): array
    {
        $row = array_merge([
            'account_no' => $account,
            'meter_no' => 'M'.substr($account, -6),
            'account_name' => 'Customer '.$account,
            'service_category' => '611',
            'account_status' => 'ACTIVE',
            'meter_status' => 'W',
            'previous_reading' => 1000,
            'current_reading' => 1010,
            'consume' => 10,
            'rate' => 10.5,
            'water_charge' => 100,
            'rural_water' => 2,
            'fire_fighting' => 1,
            'sewage' => 0,
            'service_charge' => 5,
            'previous_balance' => 50,
            'paid_this_month' => 100,
            'prev_month_payment' => 0,
            'offset_payment' => 0,
            'adjusted' => 0,
            'bill_month' => 'Jul-2026',
            'last_read_date' => new DateTimeImmutable('2026-07-20'),
            'last_act_date' => new DateTimeImmutable('2026-07-20'),
            'last_pay_date' => new DateTimeImmutable('2026-07-15'),
            'bill_status' => 'REGULAR',
        ], $overrides);

        $row['month_total'] ??= round($row['water_charge'] + $row['rural_water'] + $row['fire_fighting'] + $row['sewage'] + $row['service_charge'], 2);
        $row['balance_due'] ??= round($row['previous_balance'] + $row['month_total'] - $row['paid_this_month'], 2);

        return $row;
    }

    public function write(string $path): string
    {
        $writer = new Writer;
        $writer->openToFile($path);

        if ($this->documentMap) {
            $writer->getCurrentSheet()->setName('Document map');
            $this->add($writer, [0 => 'rptBillingDetails_ExP'], 2);

            foreach ($this->routes as $route) {
                $this->add($writer, [1 => $route['district'].' '.$route['code']], 2);
            }

            $writer->addNewSheetAndMakeItCurrent();
        }

        $writer->getCurrentSheet()->setName($this->sheet);

        $columns = $this->columns();
        $width = max($columns) + 1;

        $this->add($writer, [0 => 'Detailed Billing Report'], $width);
        $this->add($writer, [0 => 'BILL PERIOD: '.$this->period."\nREGION: ".$this->region], $width);
        $this->add($writer, [], $width);

        $all = 0;

        foreach ($this->routes as $route) {
            $this->add($writer, [0 => $route['district'].' '.$route['code']], $width);

            $header = [];

            foreach (BillingUploadService::HEADERS as $field => $label) {
                $header[$columns[$field]] = $label;
            }

            $this->add($writer, $header, $width);

            $sums = ['consume' => 0.0, 'month_total' => 0.0, 'paid_this_month' => 0.0, 'balance_due' => 0.0];

            foreach ($route['customers'] as $customer) {
                $cells = [];

                foreach (BillingUploadService::HEADERS as $field => $label) {
                    $cells[$columns[$field]] = $customer[$field] ?? null;
                }

                $this->add($writer, $cells, $width);

                foreach ($sums as $field => $value) {
                    $sums[$field] = $value + (float) $customer[$field];
                }
            }

            $count = $route['subtotal']['count'] ?? count($route['customers']);
            $subtotal = [$columns['account_no'] => 'Customer Count: '.number_format($count)];

            foreach ($sums as $field => $value) {
                $subtotal[$columns[$field]] = $route['subtotal'][$field] ?? round($value, 2);
            }

            if (! ($route['subtotal']['omit'] ?? false)) {
                $this->add($writer, $subtotal, $width);
            }

            $all += count($route['customers']);
        }

        if ($this->grandTotal) {
            $this->add($writer, [$columns['account_no'] => 'Customer Count: '.number_format($all)], $width);
        }

        foreach ($this->extra as $row) {
            $this->add($writer, $row['cells'], $width);
        }

        $writer->close();

        return $path;
    }

    /** @return array<string, int> field -> column index, a blank spacer column after every third header */
    protected function columns(): array
    {
        $columns = [];
        $i = 0;

        foreach (array_keys(BillingUploadService::HEADERS) as $n => $field) {
            $columns[$field] = $i;
            $i += ($n % 3 === 2) ? 2 : 1;
        }

        return $columns;
    }

    protected function add(Writer $writer, array $cells, int $width): void
    {
        $row = [];

        for ($i = 0; $i < $width; $i++) {
            $row[$i] = Cell::fromValue($cells[$i] ?? null);
        }

        $writer->addRow(new Row($row));
    }
}
