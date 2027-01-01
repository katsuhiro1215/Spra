<?php

namespace App\Exports;

use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;

/**
 * 会計システム SproutBooks が取り込む売上CSV。
 *
 * 機械が読むファイルなので、列名・値の形は取り込み側との約束になる。
 * maatwebsite/excel は「=」で始まる文字列を数式として扱うため使わず、fputcsv で直接書く。
 */
class AccountingSalesCsv
{
    public const HEADINGS = [
        'external_id',
        'invoice_number',
        'issue_date',
        'client_name',
        'subtotal',
        'discount_amount',
        'tax_rate',
        'tax_amount',
        'total_amount',
        'withholding_tax',
        'status',
        'paid_date',
        'description',
        'invoice_type',
        'billing_period_start',
        'billing_period_end',
    ];

    // cancelled は売上ではないが、取り込み後の取り消しに会計側で気づけるように出す
    private const STATUSES = ['sent', 'viewed', 'paid', 'overdue', 'cancelled'];

    public function __construct(
        private string $startDate,
        private string $endDate
    ) {}

    public function filename(): string
    {
        return sprintf(
            'smartsprouts-sales-%s-%s.csv',
            str_replace('-', '', $this->startDate),
            str_replace('-', '', $this->endDate)
        );
    }

    /**
     * @param  resource  $stream
     */
    public function write($stream): void
    {
        $this->writeRow($stream, self::HEADINGS);

        foreach ($this->query()->lazy(200) as $invoice) {
            $this->writeRow($stream, $this->map($invoice));
        }
    }

    private function writeRow($stream, array $row): void
    {
        // escape を空にすると、引用符は二重にする一般的なCSVの形になる
        fputcsv($stream, $row, ',', '"', '');
    }

    private function query(): Builder
    {
        return Invoice::query()
            ->whereIn('status', self::STATUSES)
            ->whereDate('issue_date', '>=', $this->startDate)
            ->whereDate('issue_date', '<=', $this->endDate)
            ->with([
                'company' => fn ($q) => $q->withTrashed(),
                'user' => fn ($q) => $q->withTrashed(),
                'user.profile',
                'items',
                'payments' => fn ($q) => $q->where('status', 'completed'),
            ])
            ->orderBy('issue_date')
            ->orderBy('invoice_number');
    }

    private function map(Invoice $invoice): array
    {
        return [
            $invoice->id,
            $invoice->invoice_number,
            $invoice->issue_date->format('Y-m-d'),
            $this->clientName($invoice),
            $this->yen($invoice->subtotal),
            $this->yen($invoice->discount_amount),
            $invoice->tax_rate,
            $this->yen($invoice->tax_amount),
            $this->yen($invoice->total_amount),
            '', // 源泉徴収税額。中央管理システムには列が無い
            $invoice->status,
            $this->paidDate($invoice),
            $this->description($invoice),
            $invoice->invoice_type,
            $invoice->billing_period_start?->format('Y-m-d'),
            $invoice->billing_period_end?->format('Y-m-d'),
        ];
    }

    private function clientName(Invoice $invoice): string
    {
        return $invoice->company?->name
            ?: $invoice->user?->profile?->full_name
            ?: (string) $invoice->user?->email;
    }

    // 請求書PDFの表示(number_format)と同じく四捨五入する。自動生成の税額には円未満が入ることがある
    private function yen(string|int|float|null $amount): int
    {
        return (int) round((float) $amount);
    }

    // invoices.paid_at は入金を登録した時刻なので使わない
    private function paidDate(Invoice $invoice): string
    {
        if ($invoice->status !== 'paid') {
            return '';
        }

        return $invoice->payments->max('payment_date')?->format('Y-m-d') ?? '';
    }

    private function description(Invoice $invoice): string
    {
        $first = $invoice->items->first();

        if (! $first) {
            return '';
        }

        $rest = $invoice->items->count() - 1;

        return $rest > 0 ? "{$first->description} ほか{$rest}件" : $first->description;
    }
}
