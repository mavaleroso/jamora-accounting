<?php

namespace App\Support;

final class WorkbookChart
{
    /** The original worksheet columns, including QBO and report memberships. */
    public static function rows(): array
    {
        $file = fopen(resource_path('jam-opticus.csv'), 'r');
        try {
            $header = fgetcsv($file, escape: '');
            $rows = [];
            while (($row = fgetcsv($file, escape: '')) !== false) {
                $rows[$row[0]] = array_combine($header, $row);
            }

            return $rows;
        } finally {
            fclose($file);
        }
    }

    public static function definitions(string $company): array
    {
        $column = match ($company) {
            'JAM_OPTICUS' => 'JO', 'A_JAMORA' => 'AJO', 'AL_JAMORA' => 'ALJ', default => 'JO',
        };
        $accounts = [];
        foreach (self::rows() as $row) {
            $code = $row['Code'];
            $type = match ($row['Class']) {
                'Asset' => $row['Group'] === 'Fixed Assets' ? 'Non-current Assets' : 'Current Assets',
                'Liability' => $code === '2400' ? 'Non-current Liabilities' : 'Current Liabilities',
                'Revenue' => $row['Group'] === 'Other Income' ? 'Other Revenue' : 'Operating Revenue',
                'Expense' => match ($row['Group']) {
                    'Cost of Goods Sold and Services' => 'Cost of Sales',
                    'Other Expenses' => 'Other Expenses',
                    default => 'Operating Expenses',
                },
                'Equity' => 'Equity',
            };
            $type = match ([$row['Class'], $row['Normal Balance']]) {
                ['Asset', 'Cr'] => 'Contra Assets',
                ['Equity', 'Dr'] => 'Contra Equity',
                ['Revenue', 'Dr'] => 'Contra Revenue',
                ['Expense', 'Cr'] => 'Contra Cost of Sales',
                default => $type,
            };
            // Clinics also release the merchandise received from JAM.
            $active = $row[$column] !== '' || in_array($code, ['4010', '4011', '4012', '5010', '5011', '5012'], true);
            $accounts[] = [
                'code' => $code, 'name' => $row['Account Name'], 'type' => $type,
                'active' => $active, 'description' => $row['Developer Notes'] ?: null,
                'cash_flow_section' => $row['Cash Flow Section'] === 'Cash' ? null : strtolower($row['Cash Flow Section']),
            ];
        }

        return $accounts;
    }

    public static function category(string $stock): int
    {
        return match ($stock) {
            'frame' => 0, 'lens' => 1, 'solution', 'contact_lens' => 2, 'accessory' => 3,
            default => throw new \InvalidArgumentException("Unsupported Optical stock type {$stock}"),
        };
    }
}
