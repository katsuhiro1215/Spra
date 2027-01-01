<?php

namespace App\Http\Controllers\Admin\Invoice;

use App\Exports\AccountingSalesCsv;
use App\Http\Controllers\Controller;
use App\Http\Requests\InvoiceRequest;
use App\Models\Contract;
use App\Models\User;
use App\Models\Company;
use App\Models\Invoice;
use App\Services\InvoiceService;
use App\Services\PaymentService;
use App\Services\ReceiptService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceController extends Controller
{
    public function __construct(
        private InvoiceService $service,
        private PaymentService $paymentService,
        private ReceiptService $receiptService
    ) {}

    public function index(Request $request): Response
    {
        $filters = $request->only(['search', 'status', 'user_id', 'company_id']);

        $invoices = $this->service->getPaginated($filters, perPage: 20);

        $stats = [
            'total' => Invoice::count(),
            'draft' => Invoice::where('status', 'draft')->count(),
            'sent' => Invoice::where('status', 'sent')->count(),
            'paid' => Invoice::where('status', 'paid')->count(),
            'overdue' => Invoice::where('status', 'overdue')->count(),
            'total_amount' => Invoice::whereIn('status', ['sent', 'viewed', 'overdue'])->sum('total_amount'),
            'paid_amount' => Invoice::where('status', 'paid')->sum('total_amount'),
        ];

        return Inertia::render('Admin/Invoices/Index', [
            'invoices' => $invoices,
            'filters'  => $filters,
            'stats'    => $stats,
            'statuses' => Invoice::STATUSES,
        ]);
    }

    /**
     * 会計システム(SproutBooks)向けの売上CSVを、発行日の期間で書き出す
     */
    public function exportAccounting(Request $request): StreamedResponse
    {
        $period = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ], attributes: [
            'start_date' => '開始日',
            'end_date' => '終了日',
        ]);

        $csv = new AccountingSalesCsv($period['start_date'], $period['end_date']);

        return response()->streamDownload(
            fn() => $csv->write(fopen('php://output', 'w')),
            $csv->filename(),
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function show(string $id): Response
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        $payments = $this->paymentService->getByInvoiceId($invoice->id);

        return Inertia::render('Admin/Invoices/Show', [
            'invoice' => $invoice,
            'payments' => $payments,
        ]);
    }

    public function create(Request $request): Response
    {
        $company = null;
        $user = null;
        $contract = null;

        // company_idパラメータがある場合、会社情報を取得
        if ($request->has('company_id')) {
            $company = Company::with(['addresses', 'users.profile'])->find($request->company_id);
        }

        // user_idパラメータがある場合、ユーザー情報を取得
        if ($request->has('user_id')) {
            $user = User::with(['profile', 'companies'])->find($request->user_id);
        }

        // contract_idパラメータがある場合、契約情報を取得
        $remainingAmount = null;
        if ($request->has('contract_id')) {
            $contract = Contract::with(['user', 'company', 'currentVersion'])->find($request->contract_id);

            if ($contract && !$contract->isRecurring()) {
                $remainingAmount = $contract->remainingAmount();
            }
        }

        return Inertia::render('Admin/Invoices/Create', [
            'contracts' => Contract::where('status', 'active')->orderBy('created_at', 'desc')->get(['id', 'contract_number', 'title', 'user_id', 'company_id']),
            'users'     => User::with('profile')->orderBy('email')->get(['id', 'email']),
            'companies' => Company::with('users.profile')->orderBy('name')->get(['id', 'name']),
            'statuses'  => Invoice::STATUSES,
            'company'   => $company,
            'user'      => $user,
            'contract'  => $contract,
            'remainingAmount' => $remainingAmount,
        ]);
    }

    public function store(InvoiceRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        // 採番とレコード作成を同一トランザクションで包み、lockForUpdate()のロックが
        // レコード作成まで保持されるようにする（ReferenceNumberServiceのロックは
        // 呼び出し元が外側のトランザクションを持つ場合のみ有効なため）
        $invoice = DB::transaction(function () use ($validated) {
            $validated['invoice_number'] = $this->service->generateInvoiceNumber();

            return $this->service->create($validated);
        });

        return redirect()->route('admin.invoice.show', $invoice->id)
            ->with('success', __('messages.created', ['attribute' => '請求書']));
    }

    public function edit(string $id): Response|RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        // 送付済みまたは支払い済みの請求書は編集不可
        if (in_array($invoice->status, ['sent', 'viewed', 'paid', 'overdue'])) {
            return redirect()->route('admin.invoice.show', $invoice->id)
                ->with('error', __('messages.invoice.cannot_edit'));
        }

        $remainingAmount = null;
        if ($invoice->contract && !$invoice->contract->isRecurring()) {
            // 編集中の請求書自身は残金の計算から除外する
            $remainingAmount = $invoice->contract->remainingAmount($invoice->id);
        }

        return Inertia::render('Admin/Invoices/Edit', [
            'invoice'   => $invoice,
            'contracts' => Contract::where('status', 'active')->orderBy('created_at', 'desc')->get(['id', 'contract_number', 'title', 'user_id', 'company_id']),
            'users'     => User::with('profile')->orderBy('email')->get(['id', 'email']),
            'companies' => Company::with('users.profile')->orderBy('name')->get(['id', 'name']),
            'statuses'  => Invoice::STATUSES,
            'remainingAmount' => $remainingAmount,
        ]);
    }

    public function update(InvoiceRequest $request, string $id): RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        // 送付済みまたは支払い済みの請求書は更新不可
        if (in_array($invoice->status, ['sent', 'viewed', 'paid', 'overdue'])) {
            return redirect()->route('admin.invoice.show', $invoice->id)
                ->with('error', __('messages.invoice.cannot_edit'));
        }

        $validated = $request->validated();

        $this->service->update($invoice, $validated);

        return redirect()->route('admin.invoice.show', $invoice->id)
            ->with('success', __('messages.updated', ['attribute' => '請求書']));
    }

    public function destroy(string $id): RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        // 下書き以外は削除不可
        if ($invoice->status !== 'draft') {
            return redirect()->route('admin.invoice.index')
                ->with('error', __('messages.invoice.draft_only_deletable'));
        }

        $invoice->delete();

        return redirect()->route('admin.invoice.index')
            ->with('success', __('messages.deleted', ['attribute' => '請求書']));
    }

    public function send(string $id): RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        // 必須項目をバリデーション
        $missingFields = [];

        if (!$invoice->billing_period_start || !$invoice->billing_period_end) {
            $missingFields[] = '請求期間';
        }
        if ($invoice->total_amount <= 0) {
            $missingFields[] = '請求額（0より大きい値）';
        }
        if (!$invoice->due_date) {
            $missingFields[] = '支払期限';
        }
        if (!$invoice->user || !$invoice->user->email) {
            $missingFields[] = 'クライアントのメールアドレス';
        }

        if (!empty($missingFields)) {
            $message = '以下の項目が入力されていません: ' . implode(', ', $missingFields);
            return back()->with('error', $message);
        }

        // ステータスチェック
        if ($invoice->status !== 'draft') {
            return back()->with('error', __('messages.invoice.draft_only_deliverable'));
        }

        // ステータスは即時更新（メール送信の成否に依存させない）
        $invoice->update([
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        // メール内の入金通知リンク（ログイン不要）用のトークンを発行
        $invoice->issuePaymentReportToken();

        $invoice->user?->notify(new \App\Notifications\InvoiceSent($invoice));

        // メール送信ジョブをディスパッチ（失敗してもステータスには影響しない）
        \App\Jobs\SendInvoiceJob::dispatch($invoice);

        return back()->with('success', __('messages.delivered', ['attribute' => '請求書']));
    }

    public function recordPayment(Request $request, string $id): RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        $validated = $request->validate([
            'amount'            => 'required|numeric|min:0',
            'payment_method'    => 'required|string|in:bank_transfer,credit_card,cash,other',
            'payment_date'      => 'required|date',
            'payment_type'      => 'nullable|string|in:deposit,interim,final,full',
            'transaction_id'    => 'nullable|string|max:255',
            'notes'             => 'nullable|string',
        ]);

        $wasReceiptIssued = (bool) $invoice->receipt;

        $this->paymentService->create(array_merge($validated, [
            'invoice_id' => $invoice->id,
            'status' => 'completed',
            'confirmed_by' => auth('admins')->id(),
        ]));

        // 請求額に達した場合、領収書が下書きとして作成される（送信はしない）
        // 内容を確認してから送信できるよう、領収書詳細画面へ遷移する
        $freshInvoice = $invoice->fresh('receipt');
        if ($freshInvoice?->receipt && !$wasReceiptIssued) {
            return redirect()
                ->route('admin.receipt.show', $freshInvoice->receipt->id)
                ->with('success', __('messages.invoice.payment_recorded_receipt_created'));
        }

        return back()->with('success', __('messages.recorded', ['attribute' => '入金']));
    }

    public function downloadPdf(string $id)
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        $invoice->load('items');
        $status_label = $this->getStatusLabel($invoice->status);

        $pdf = Pdf::loadView('pdfs.invoice', compact('invoice', 'status_label'))
            ->setPaper('A4', 'portrait');
        \App\Support\PdfFontRegistrar::registerDomPdf($pdf);

        $filename = sprintf('請求書_%s_%s.pdf', $invoice->invoice_number, date('Ymd'));

        return $pdf->download($filename);
    }

    public function previewPdf(string $id)
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        $invoice->load('items');
        $status_label = $this->getStatusLabel($invoice->status);

        $pdf = Pdf::loadView('pdfs.invoice', compact('invoice', 'status_label'))
            ->setPaper('A4', 'portrait');
        \App\Support\PdfFontRegistrar::registerDomPdf($pdf);

        return $pdf->stream();
    }

    public function overdueList(): Response
    {
        $invoices = $this->service->getOverdueInvoices();

        return Inertia::render('Admin/Invoices/Overdue', [
            'invoices' => $invoices,
        ]);
    }

    /**
     * ステータスの日本語ラベルを取得
     */
    private function getStatusLabel(string $status): string
    {
        return match ($status) {
            'draft' => '下書き',
            'sent' => '送付済み',
            'viewed' => '確認済み',
            'paid' => '支払済み',
            'overdue' => '期限超過',
            default => $status,
        };
    }

    /**
     * 入金確認（金額照合なしの手動確定）
     *
     * 現金手渡しなど、ユーザーからの入金通知を経由しないケース向けの手動確定操作。
     * 通常の入金記録(recordPayment)と同様にPaymentレコードを作成するため、
     * 請求額との比較・領収書自動発行は他の経路と同じロジックで行われる。
     */
    public function confirmPayment(string $id): RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        // すでに支払い済みの場合はエラー
        if ($invoice->status === 'paid') {
            return back()->with('error', __('messages.invoice.already_paid'));
        }

        try {
            $wasReceiptIssued = (bool) $invoice->receipt;

            $this->paymentService->create([
                'invoice_id' => $invoice->id,
                'company_id' => $invoice->company_id,
                'amount' => $invoice->balance,
                'payment_method' => 'other',
                'payment_date' => now()->toDateString(),
                'notes' => '管理者による確認（金額照合なしの手動確定）',
                'status' => 'completed',
                'confirmed_by' => auth('admins')->id(),
                'confirmed_at' => now(),
            ]);

            // 請求額に達した場合、領収書が下書きとして作成される（送信はしない）
            // 内容を確認してから送信できるよう、領収書詳細画面へ遷移する
            $freshInvoice = $invoice->fresh('receipt');
            if ($freshInvoice?->receipt && !$wasReceiptIssued) {
                return redirect()
                    ->route('admin.receipt.show', $freshInvoice->receipt->id)
                    ->with('success', __('messages.invoice.payment_confirmed_receipt_created'));
            }

            return back()->with('success', __('messages.confirmed', ['attribute' => '入金']));
        } catch (\Exception $e) {
            return back()->with('error', __('messages.action_failed_detail', ['attribute' => '入金確認処理', 'message' => $e->getMessage()]));
        }
    }

    /**
     * 請求書を再送信
     */
    public function resend(string $id): RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        // 下書きまたは支払い済みの請求書は再送不可
        if ($invoice->status === 'draft') {
            return back()->with('error', __('messages.invoice.draft_cannot_resend'));
        }

        if ($invoice->status === 'paid') {
            return back()->with('error', __('messages.invoice.paid_cannot_resend'));
        }

        try {
            $this->service->resendInvoice($invoice);
            return back()->with('success', __('messages.resent', ['attribute' => '請求書']));
        } catch (\Exception $e) {
            return back()->with('error', __('messages.action_failed_detail', ['attribute' => '請求書の再送信', 'message' => $e->getMessage()]));
        }
    }



    /**
     * 領収書を発行（手動、通常は支払済み時に自動発行される）
     */
    public function issueReceipt(string $id, Request $request): RedirectResponse
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        try {
            $paymentId = $request->input('payment_id');
            $payment = $paymentId
                ? $invoice->payments()->where('id', $paymentId)->first()
                : null;

            $receipt = $this->receiptService->issueReceipt($invoice, $payment);

            // 領収書をユーザーに送付
            $this->receiptService->sendReceipt($receipt);

            return redirect()->route('admin.invoice.show', $invoice->id)
                ->with('success', __('messages.receipt.issued_and_delivered'));
        } catch (\Exception $e) {
            return back()->with('error', __('messages.action_failed_detail', ['attribute' => '領収書の発行', 'message' => $e->getMessage()]));
        }
    }

    /**
     * 領収書をダウンロード
     */
    public function downloadReceipt(string $id)
    {
        $invoice = $this->service->findById($id);
        abort_unless($invoice, 404);

        $receipt = $invoice->receipt;
        abort_unless($receipt?->pdf_path, 404);

        return response()->download(
            storage_path('app/' . $receipt->pdf_path),
            $receipt->receipt_number . '.pdf'
        );
    }
}
