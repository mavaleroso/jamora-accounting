import { formatAmount } from '@/components/finance/format';

export type PriceSnapshot = {
    gross: number;
    vat_removed: number;
    category: number;
    type: number;
    doctor: number;
    payable: number;
    net_sales: number;
    vat: number;
    exempt: boolean;
};

export type PricedLine = { pricing_cents?: PriceSnapshot | null };

export function priceBreakdown(lines: PricedLine[]) {
    const prices = lines.map((line) => line.pricing_cents);
    if (
        !prices.length ||
        !prices.every(
            (price): price is PriceSnapshot =>
                !!price &&
                [price.gross, price.vat_removed, price.category, price.type, price.doctor, price.payable, price.net_sales, price.vat].every(
                    Number.isInteger,
                ),
        )
    ) {
        return null;
    }
    const sum = (select: (p: PriceSnapshot) => number) => prices.reduce((amount, p) => amount + select(p), 0) / 100;
    return {
        gross: sum((p) => p.gross),
        relief: sum((p) => p.vat_removed),
        category: sum((p) => p.category),
        items: sum((p) => p.type),
        doctor: sum((p) => p.doctor),
        taxable: sum((p) => (p.exempt ? 0 : p.net_sales)),
        exempt: sum((p) => (p.exempt ? p.net_sales : 0)),
        vat: sum((p) => p.vat),
    };
}

export function PriceBreakdown({ amounts, senior }: { amounts: NonNullable<ReturnType<typeof priceBreakdown>>; senior: boolean }) {
    const rows: [string, number][] = [
        ['Tag price total', amounts.gross],
        ['VAT removed', -amounts.relief],
        [senior ? 'Senior / PWD discount' : 'Category discount', -amounts.category],
        ['Item discounts', -amounts.items],
        ["Doctor's discount", -amounts.doctor],
        ['VATable sales', amounts.taxable],
        ['VAT-exempt sales', amounts.exempt],
        ['VAT included', amounts.vat],
    ];
    return (
        <dl className="space-y-2 text-sm">
            {rows.map(([label, value], index) => (
                <div key={label} className={'flex justify-between gap-2 ' + (index === 5 ? 'border-t pt-2' : '')}>
                    <dt className="text-muted-foreground">{label}</dt>
                    <dd className="font-mono tabular-nums">{formatAmount(value)}</dd>
                </div>
            ))}
        </dl>
    );
}
