<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

class IncomeStatementExport implements FromArray, WithHeadings
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        protected array $data
    ) {}

    public function array(): array
    {
        $rows = [];

        foreach ($this->data['sections'] as $title => $lines) {
            $rows[] = [$title, '', ''];
            foreach ($lines as $line) {
                $rows[] = [$line['account_code'], $line['account_name'], $line['amount']];
            }
            $rows[] = ['', 'Total '.strtolower($title), $this->data['section_totals'][$title]];
            if ($title === 'Cost of goods sold') {
                $rows[] = ['', 'Gross profit', $this->data['gross_profit']];
            }
            if ($title === 'Operating expenses') {
                $rows[] = ['', 'Net operating income', $this->data['operating_income']];
            }
            $rows[] = ['', '', ''];
        }
        $rows[] = ['', 'Net Income', $this->data['net_income']];

        return $rows;
    }

    public function headings(): array
    {
        return ['Account Code', 'Account Name', 'Amount'];
    }
}
