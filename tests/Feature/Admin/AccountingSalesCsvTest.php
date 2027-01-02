<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Company;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountingSalesCsvTest extends TestCase
{
    use RefreshDatabase;

    private Admin $admin;

    private User $user;

    private Contract $contract;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);

        $this->admin = Admin::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->user = User::factory()->create(['email' => 'client@example.com']);
        $this->contract = Contract::create([
            'contract_number' => 'C-CSV-'.Str::random(6),
            'user_id' => $this->user->id,
            'title' => 'テスト契約',
            'start_date' => '2026-01-01',
            'created_by' => $this->admin->id,
        ]);
    }

    private function makeInvoice(array $attributes = []): Invoice
    {
        return Invoice::create($attributes + [
            'invoice_number' => 'INV-'.Str::random(8),
            'contract_id' => $this->contract->id,
            'user_id' => $this->user->id,
            'issue_date' => '2026-03-15',
            'due_date' => '2026-04-15',
            'status' => 'sent',
            'subtotal' => 100000,
            'tax_rate' => 10,
            'tax_amount' => 10000,
            'total_amount' => 110000,
        ]);
    }

    /**
     * @return array<string, array<string, string>> 請求書番号をキーにした行
     */
    private function export(string $start = '2026-01-01', string $end = '2026-12-31'): array
    {
        $response = $this->actingAs($this->admin, 'admins')->get(
            route('admin.invoice.export-accounting', ['start_date' => $start, 'end_date' => $end])
        );
        $response->assertOk();

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $response->streamedContent());
        rewind($stream);

        $headings = fgetcsv($stream, null, ',', '"', '');
        $rows = [];
        while (($line = fgetcsv($stream, null, ',', '"', '')) !== false) {
            $row = array_combine($headings, $line);
            $rows[$row['invoice_number']] = $row;
        }

        return $rows;
    }

    public function test_file_name_and_headings_follow_the_agreed_format(): void
    {
        $response = $this->actingAs($this->admin, 'admins')->get(
            route('admin.invoice.export-accounting', ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'])
        );

        $response->assertOk();
        $response->assertDownload('smartsprouts-sales-20260101-20261231.csv');
        $this->assertSame(
            'external_id,invoice_number,issue_date,client_name,subtotal,discount_amount,tax_rate,tax_amount,'
            .'total_amount,withholding_tax,status,paid_date,description,invoice_type,billing_period_start,billing_period_end',
            trim($response->streamedContent())
        );
    }

    public function test_both_ends_of_the_period_are_included_in_date_order(): void
    {
        $this->makeInvoice(['invoice_number' => 'BEFORE', 'issue_date' => '2026-02-28']);
        $this->makeInvoice(['invoice_number' => 'LAST', 'issue_date' => '2026-03-31']);
        $this->makeInvoice(['invoice_number' => 'FIRST', 'issue_date' => '2026-03-01']);
        $this->makeInvoice(['invoice_number' => 'AFTER', 'issue_date' => '2026-04-01']);

        $this->assertSame(['FIRST', 'LAST'], array_keys($this->export('2026-03-01', '2026-03-31')));
    }

    public function test_drafts_and_deleted_invoices_are_left_out_but_cancelled_ones_are_kept(): void
    {
        $this->makeInvoice(['invoice_number' => 'DRAFT', 'status' => 'draft']);
        $this->makeInvoice(['invoice_number' => 'DELETED'])->delete();
        $this->makeInvoice(['invoice_number' => 'CANCELLED', 'status' => 'cancelled']);

        $this->assertSame(['CANCELLED'], array_keys($this->export()));
    }

    public function test_amounts_are_rounded_to_whole_yen(): void
    {
        $this->makeInvoice([
            'invoice_number' => 'ROUND',
            'subtotal' => 3333,
            'tax_amount' => 333.30,
            'total_amount' => 3666.30,
        ]);

        $row = $this->export()['ROUND'];

        $this->assertSame('3333', $row['subtotal']);
        $this->assertSame('0', $row['discount_amount']);
        $this->assertSame('10.00', $row['tax_rate']);
        $this->assertSame('333', $row['tax_amount']);
        $this->assertSame('3666', $row['total_amount']);
        $this->assertSame('', $row['withholding_tax']);
    }

    public function test_paid_date_is_the_latest_completed_payment_date_not_the_registration_time(): void
    {
        $invoice = $this->makeInvoice(['invoice_number' => 'PAID', 'status' => 'paid', 'paid_at' => '2026-05-20 10:00:00']);
        $invoice->payments()->create(['amount' => 50000, 'payment_date' => '2026-04-10', 'status' => 'completed']);
        $invoice->payments()->create(['amount' => 60000, 'payment_date' => '2026-04-30', 'status' => 'completed']);
        $invoice->payments()->create(['amount' => 60000, 'payment_date' => '2026-06-01', 'status' => 'failed']);

        $unpaid = $this->makeInvoice(['invoice_number' => 'PARTIAL']);
        $unpaid->payments()->create(['amount' => 1000, 'payment_date' => '2026-04-10', 'status' => 'completed']);

        $rows = $this->export();

        $this->assertSame('2026-04-30', $rows['PAID']['paid_date']);
        $this->assertSame('', $rows['PARTIAL']['paid_date']);
    }

    public function test_client_name_uses_company_then_profile_then_email_including_deleted_records(): void
    {
        $company = Company::factory()->create(['name' => '=株式会社サンプル']);
        $this->makeInvoice(['invoice_number' => 'COMPANY', 'company_id' => $company->id]);

        $deleted = Company::factory()->create(['name' => '削除した会社']);
        $this->makeInvoice(['invoice_number' => 'DELETED-COMPANY', 'company_id' => $deleted->id]);
        $deleted->delete();

        $this->makeInvoice(['invoice_number' => 'EMAIL']);

        $named = User::factory()->create();
        $named->profile()->updateOrCreate([], ['last_name' => '山田', 'first_name' => '花子']);
        $this->makeInvoice(['invoice_number' => 'PROFILE', 'user_id' => $named->id]);
        $named->delete();

        $rows = $this->export();

        // 値は加工しない(数式よけの ' も付けない)
        $this->assertSame('=株式会社サンプル', $rows['COMPANY']['client_name']);
        $this->assertSame('削除した会社', $rows['DELETED-COMPANY']['client_name']);
        $this->assertSame('client@example.com', $rows['EMAIL']['client_name']);
        $this->assertSame('山田 花子', $rows['PROFILE']['client_name']);
    }

    public function test_description_shows_the_first_item_and_the_number_of_others(): void
    {
        $invoice = $this->makeInvoice([
            'invoice_number' => 'ITEMS',
            'billing_period_start' => '2026-03-01',
            'billing_period_end' => '2026-03-31',
        ]);
        foreach (['保守, "月額"', 'ホームページ制作', '撮影'] as $order => $description) {
            // 並び順の確認のため、後ろの明細から作る
            $invoice->items()->create([
                'description' => $description,
                'quantity' => 1,
                'unit_price' => 100,
                'amount' => 100,
                'sort_order' => $order,
            ]);
        }
        $this->makeInvoice(['invoice_number' => 'NO-ITEMS']);

        $rows = $this->export();

        $this->assertSame('保守, "月額" ほか2件', $rows['ITEMS']['description']);
        $this->assertSame('2026-03-01', $rows['ITEMS']['billing_period_start']);
        $this->assertSame('2026-03-31', $rows['ITEMS']['billing_period_end']);
        $this->assertSame('', $rows['NO-ITEMS']['description']);
        $this->assertSame('', $rows['NO-ITEMS']['billing_period_start']);
    }

    public function test_period_must_be_valid(): void
    {
        $this->actingAs($this->admin, 'admins')
            ->get(route('admin.invoice.export-accounting', ['start_date' => '2026-12-31', 'end_date' => '2026-01-01']))
            ->assertSessionHasErrors('end_date');

        $this->actingAs($this->admin, 'admins')
            ->get(route('admin.invoice.export-accounting'))
            ->assertSessionHasErrors(['start_date', 'end_date']);
    }

    public function test_guests_and_admins_without_permission_cannot_export(): void
    {
        $url = route('admin.invoice.export-accounting', ['start_date' => '2026-01-01', 'end_date' => '2026-12-31']);

        $this->get($url)->assertRedirect();

        $editor = Admin::factory()->create(['role' => 'editor', 'status' => 'active']);
        $this->actingAs($editor, 'admins')->get($url)->assertForbidden();
    }
}
