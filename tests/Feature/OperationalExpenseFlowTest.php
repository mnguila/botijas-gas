<?php

namespace Tests\Feature;

use App\Models\OperationalExpense;
use App\Models\CashAccount;
use App\Models\Permission;
use App\Models\User;
use App\Services\AccessGrantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OperationalExpenseFlowTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name, array $keys): User
    {
        $user = User::create(['name' => $name, 'username' => strtolower($name), 'password' => 'password123', 'is_active' => true]);
        foreach ($keys as $key) $user->directPermissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => config('access.permissions')[$key]]));
        return $user;
    }

    public function test_expenses_are_in_the_single_menu_and_its_access_scope(): void
    {
        $operator = $this->user('Operador', ['expenses.create']);
        $this->actingAs($operator)->get('/dashboard')->assertOk()
            ->assertSee('href="'.route('expenses.index').'"', false)
            ->assertDontSee('href="'.route('access.users').'"', false);
        $this->get('/expenses')->assertOk()
            ->assertSee('href="'.route('expenses.index').'"', false)
            ->assertSee('VENDAS DE BOTIJAS');

        $manager = $this->user('Gestor', ['access.manage', 'access.grant.botijas']);
        $allowed = app(AccessGrantScope::class)->permissions($manager)->pluck('key')->all();
        $this->assertContains('expenses.create', $allowed);
        $this->assertContains('expenses.approve', $allowed);
        $this->assertContains('expenses.view', $allowed);
        $this->assertContains('expenses.daily.view', $allowed);
        $this->assertContains('expenses.monthly.view', $allowed);
        $this->assertArrayNotHasKey('financeiro', config('access.areas'));
    }

    public function test_simple_expense_is_effective_immediately_and_can_be_cancelled(): void
    {
        Storage::fake('local');
        $clerk = $this->user('Operador', ['expenses.create']);
        $approver = $this->user('Gestor', ['expenses.approve', 'expenses.view', 'expenses.daily.view', 'expenses.monthly.view']);
        $outsider = $this->user('Outro', ['expenses.create']);

        $this->actingAs($clerk)->get('/expenses')->assertOk()->assertSee('Registar despesa')
            ->assertDontSee('Caixa de origem')->assertDontSee('Matrícula do camião');
        $this->post('/expenses', [
            'expense_date' => now()->toDateString(), 'category' => 'Reparação de viatura',
            'description' => 'Reparação urgente de uma avaria', 'amount' => '250.50',
            'receipt' => UploadedFile::fake()->create('recibo.pdf', 20, 'application/pdf'),
        ])->assertSessionHas('success');

        $expense = OperationalExpense::firstOrFail();
        $this->assertSame('approved', $expense->status);
        $this->assertNull($expense->cash_account_id);
        $this->assertNull($expense->vehicle_plate);
        $this->assertSame(25050, $expense->amount_cents);
        $this->actingAs($outsider)->get("/expenses/{$expense->id}/receipt")->assertForbidden();
        $this->actingAs($clerk)->get("/expenses/{$expense->id}/receipt")->assertOk();
        $this->post("/expenses/{$expense->id}/cancel", ['reason' => 'Engano'])->assertForbidden();

        $this->actingAs($approver)->get('/expenses')->assertOk()
            ->assertSee('Ver detalhes')
            ->assertSee('id="expense-reason-dialog"', false)
            ->assertSee('data-expense-action-title="Anular despesa"', false)
            ->assertDontSee('Aprovar</button>')
            ->assertDontSee('<small>Reparação urgente de uma avaria</small>', false)
            ->assertDontSee('<input name="reason"', false);
        $this->get('/expenses')->assertOk()->assertViewHas('approvedCents', 25050)->assertSee('250,50');
        $this->actingAs($clerk)->get('/dashboard')->assertOk()->assertDontSee('id="dashboard-expenses-title"', false);
        $this->actingAs($approver)->get('/dashboard')->assertOk()->assertViewHas('dailyExpenseCents', 25050)->assertViewHas('monthlyExpenseCents', 25050)
            ->assertSee('id="dashboard-expenses-title"', false);
        $this->post("/expenses/{$expense->id}/cancel", [])->assertSessionHasErrors('reason');
        $this->post("/expenses/{$expense->id}/cancel", ['reason' => 'Registo duplicado'])->assertSessionHas('success');
        $this->assertSame('cancelled', $expense->fresh()->status);
        $this->get('/dashboard')->assertViewHas('dailyExpenseCents', 0);
        $this->post("/expenses/{$expense->id}/cancel", ['reason' => 'Outra vez'])->assertStatus(409);
        $this->get('/expenses')->assertOk()->assertSee('data-expense-reason="Registo duplicado"', false)
            ->assertDontSee('<small class="muted">Registo duplicado</small>', false);
        $this->get('/cash-accounts')->assertNotFound();
    }

    public function test_dashboard_expense_totals_require_their_own_permission(): void
    {
        $operator = $this->user('Operador', ['expenses.create']);
        $viewer = $this->user('Leitor', ['expenses.daily.view']);
        $monthlyViewer = $this->user('Mensal', ['expenses.monthly.view']);
        OperationalExpense::create([
            'expense_date' => today()->toDateString(), 'category' => 'Outros',
            'description' => 'Despesa do dia', 'amount_cents' => 12000,
            'status' => 'approved', 'created_by_user_id' => $operator->id,
        ]);
        OperationalExpense::create([
            'expense_date' => today()->toDateString(), 'category' => 'Outros',
            'description' => 'Despesa anulada', 'amount_cents' => 5000,
            'status' => 'cancelled', 'created_by_user_id' => $operator->id,
        ]);

        $this->actingAs($operator)->get('/dashboard')->assertOk()->assertDontSee('id="dashboard-expenses-title"', false);
        $this->actingAs($viewer)->get('/dashboard')->assertOk()
            ->assertViewHas('dailyExpenseCents', 12000)->assertViewHas('monthlyExpenseCents', 0)
            ->assertSee('id="dashboard-expenses-title"', false)
            ->assertSee('Hoje')->assertDontSee('Este mês')
            ->assertDontSee('>Ver despesas</a>', false);
        $this->get('/expenses')->assertForbidden();
        $this->actingAs($monthlyViewer)->get('/dashboard')->assertOk()
            ->assertViewHas('dailyExpenseCents', 0)->assertViewHas('monthlyExpenseCents', 12000)
            ->assertSee('Este mês')->assertDontSee('Despesas registadas hoje');
        $this->get('/expenses')->assertForbidden();
    }

    public function test_previous_combined_permission_grants_both_new_views(): void
    {
        $old = Permission::create(['key' => 'expenses.summary.view', 'label' => 'Ver totais de despesas']);
        $viewer = $this->user('Leitor', []);
        $viewer->directPermissions()->attach($old);

        $migration = require database_path('migrations/2026_12_21_000003_split_expense_dashboard_permissions.php');
        $migration->up();

        $this->assertFalse(Permission::where('key', 'expenses.summary.view')->exists());
        $this->assertTrue($viewer->hasPermission('expenses.daily.view'));
        $this->assertTrue($viewer->hasPermission('expenses.monthly.view'));
    }

    public function test_invalid_expenses_do_not_enter_totals_and_new_expenses_need_no_approval(): void
    {
        $clerk = $this->user('Operador', ['expenses.create']);
        $approver = $this->user('Aprovador', ['expenses.approve']);
        $this->actingAs($clerk)->get('/expenses')->assertOk()
            ->assertSee('max="'.today()->toDateString().'"', false);
        $this->post('/expenses', [
            'expense_date' => today()->addDay()->toDateString(), 'category' => 'Outros',
            'description' => 'Despesa lançada para amanhã', 'amount' => '80.00',
        ])->assertSessionHasErrors('expense_date');
        $this->assertSame(0, OperationalExpense::count());
        $this->actingAs($clerk)->post('/expenses', [
            'expense_date' => now()->toDateString(), 'category' => 'Outros',
            'description' => 'Equipamento avariado', 'amount' => '0.00',
        ])->assertSessionHasErrors('amount');
        $this->post('/expenses', [
            'expense_date' => now()->toDateString(), 'category' => 'Outros',
            'description' => 'Equipamento avariado', 'amount' => '80.00',
        ])->assertSessionHas('success');
        $expense = OperationalExpense::firstOrFail();
        $this->assertSame('approved', $expense->status);
        $this->actingAs($approver)->get('/expenses')->assertViewHas('approvedCents', 8000);
        $this->post("/expenses/{$expense->id}/reject", ['reason' => 'Sem documentação suficiente'])->assertNotFound();
        $this->post("/expenses/{$expense->id}/approve")->assertNotFound();
    }

    public function test_existing_pending_expense_is_activated_by_migration(): void
    {
        $creator = $this->user('Operador', ['expenses.create']);
        $approver = $this->user('Aprovador', ['expenses.approve']);
        $account = CashAccount::firstOrFail();
        $expense = OperationalExpense::forceCreate([
            'expense_date' => now()->toDateString(), 'category' => 'Outros',
            'description' => 'Despesa registada antes da simplificação', 'amount_cents' => 9000,
            'cash_account_id' => $account->id, 'vehicle_plate' => 'ABC-123-MP',
            'status' => 'pending', 'created_by_user_id' => $creator->id,
        ]);

        $migration = require database_path('migrations/2026_12_21_000001_activate_pending_operational_expenses.php');
        $migration->up();
        $this->assertSame('approved', $expense->fresh()->status);
        $this->assertSame(0, $account->fresh()->balance_cents);
        $this->actingAs($approver)->get('/expenses')->assertOk()->assertSee('Despesa registada antes da simplificação')
            ->assertDontSee('ABC-123-MP');
    }
}
