<?php

use App\Enums\BudgetLineKind;
use App\Enums\CardBrand;
use App\Enums\ExpenseCategory;
use App\Models\BudgetLine;
use App\Models\BudgetLineAmount;
use App\Models\BudgetLinePayment;
use App\Models\Card;
use App\Models\CardMonthAmount;
use App\Models\CashPurchase;
use App\Models\Installment;
use App\Models\Purchase;
use App\Models\User;

beforeEach(function (): void {
    $this->travelTo('2026-07-15');
});

function aiExportFor(User $user): string
{
    return test()->actingAs($user)->get(route('ai-export'))->streamedContent();
}

/**
 * As linhas de dados do bloco CSV de uma secao, sem o cabecalho.
 *
 * @return array<int, string>
 */
function aiExportRows(string $markdown, string $section): array
{
    preg_match('/^## '.preg_quote($section, '/')."\n\n```csv\n(.*?)```/ms", $markdown, $matches);

    return array_slice(explode("\n", trim($matches[1])), 1);
}

function aiExportPurchase(Card $card, array $attributes, array $dueDates, int $installmentCents): Purchase
{
    $purchase = Purchase::factory()->for($card)->create([
        'installments_count' => count($dueDates),
        'total_amount_cents' => $installmentCents * count($dueDates),
        ...$attributes,
    ]);

    foreach ($dueDates as $index => $dueDate) {
        Installment::factory()->for($purchase)->create([
            'number' => $index + 1,
            'due_date' => $dueDate,
            'amount_cents' => $installmentCents,
        ]);
    }

    return $purchase;
}

it('exige login', function (): void {
    $this->get(route('ai-export'))->assertRedirect(route('login'));
});

it('baixa um arquivo markdown com a data do dia no nome', function (): void {
    $response = $this->actingAs(User::factory()->create())->get(route('ai-export'));

    $response->assertDownload('meus-parcelamentos-para-ia-2026-07-15.md');
    expect($response->headers->get('Content-Type'))->toBe('text/markdown; charset=UTF-8');
});

it('explica as regras do app antes dos dados', function (): void {
    $markdown = aiExportFor(User::factory()->create());

    expect($markdown)
        ->toStartWith('# Meus Parcelamentos: dados para análise')
        ->toContain('Exportado em 2026-07-15.')
        ->toContain('## Como ler');
});

it('nao expoe nome nem e-mail do usuario', function (): void {
    $user = User::factory()->create(['name' => 'Fulano Sigiloso', 'email' => 'fulano@sigilo.test']);

    expect(aiExportFor($user))
        ->not->toContain('Fulano Sigiloso')
        ->not->toContain('fulano@sigilo.test');
});

it('lista os cartoes com o saldo parcelado em aberto', function (): void {
    $user = User::factory()->create();
    $card = Card::factory()->for($user)->create([
        'name' => 'Nubank',
        'last_four_digits' => '8291',
        'brand' => CardBrand::Mastercard,
        'credit_limit_cents' => 5_000_00,
        'closing_day' => 3,
        'due_day' => 10,
    ]);
    aiExportPurchase($card, [], ['2026-06-10', '2026-07-15', '2026-08-10'], 100_00);

    expect(aiExportRows(aiExportFor($user), 'Cartões'))
        ->toBe(['"Nubank •••• 8291",Mastercard,5000.00,3,10,200.00']);
});

it('descreve a compra parcelada com o que ja foi pago e o que falta', function (): void {
    $user = User::factory()->create();
    $card = Card::factory()->for($user)->create(['name' => 'Nubank', 'last_four_digits' => '8291']);
    aiExportPurchase($card, [
        'description' => 'Sofá de canto',
        'merchant' => 'Tok&Stok',
        'notes' => 'Presente, dividido',
        'category' => ExpenseCategory::Casa,
        'purchased_at' => '2026-05-20',
    ], ['2026-06-10', '2026-07-10', '2026-08-10', '2026-09-10'], 250_00);

    expect(aiExportRows(aiExportFor($user), 'Compras parceladas'))
        ->toBe(['2026-05-20,"Nubank •••• 8291","Sofá de canto",Tok&Stok,Casa,"Presente, dividido",1000.00,4,2,500.00,2026-06-10,2026-09-10']);
});

it('soma as parcelas por mes e cartao', function (): void {
    $user = User::factory()->create();
    $nubank = Card::factory()->for($user)->create(['name' => 'Nubank', 'last_four_digits' => '8291']);
    $itau = Card::factory()->for($user)->create(['name' => 'Itaú', 'last_four_digits' => '1111']);
    aiExportPurchase($nubank, [], ['2026-07-10', '2026-08-10'], 100_00);
    aiExportPurchase($nubank, [], ['2026-08-10'], 50_00);
    aiExportPurchase($itau, [], ['2026-08-05'], 30_00);

    expect(aiExportRows(aiExportFor($user), 'Parcelas por mês e cartão'))->toBe([
        '2026-07,"Nubank •••• 8291",100.00',
        '2026-08,"Itaú •••• 1111",30.00',
        '2026-08,"Nubank •••• 8291",150.00',
    ]);
});

it('lista as compras a vista com o mes da fatura', function (): void {
    $user = User::factory()->create();
    $card = Card::factory()->for($user)->create(['name' => 'Nubank', 'last_four_digits' => '8291']);
    CashPurchase::factory()->for($card)->create([
        'description' => 'Padaria do Bairro',
        'amount_cents' => 19_90,
        'purchased_at' => '2026-07-05',
        'billed_at' => '2026-08-10',
        'category' => null,
    ]);

    expect(aiExportRows(aiExportFor($user), 'Compras à vista'))
        ->toBe(['2026-07-05,2026-08,"Nubank •••• 8291","Padaria do Bairro",,19.90']);
});

it('traz o planejamento do ano corrente com linhas, cartoes e totais', function (): void {
    $user = User::factory()->create();
    $income = BudgetLine::factory()->for($user)->create([
        'kind' => BudgetLineKind::Income, 'name' => 'Entrada', 'default_amount_cents' => 0, 'position' => 0,
    ]);
    BudgetLineAmount::factory()->for($income)->create(['month' => '2026-07-01', 'amount_cents' => 8_000_00]);
    $rent = BudgetLine::factory()->for($user)->create([
        'kind' => BudgetLineKind::Expense, 'name' => 'Aluguel', 'default_amount_cents' => 2_000_00, 'position' => 1,
    ]);
    BudgetLinePayment::factory()->for($rent)->create(['month' => '2026-07-01']);
    $card = Card::factory()->for($user)->create(['name' => 'Nubank', 'last_four_digits' => '8291']);
    aiExportPurchase($card, [], ['2026-07-10'], 100_00);
    CardMonthAmount::factory()->for($card)->create(['month' => '2026-07-01', 'amount_cents' => 900_00]);

    $markdown = aiExportFor($user);

    expect(aiExportRows($markdown, 'Planejamento de 2026: linhas'))
        ->toHaveCount(36)
        ->toContain('2026-07,Entrada,Entrada,8000.00,sim,nao')
        ->toContain('2026-07,Saída,Aluguel,2000.00,nao,sim')
        ->toContain('2026-07,Cartão,"Nubank •••• 8291",900.00,sim,nao')
        ->toContain('2026-08,Cartão,"Nubank •••• 8291",0.00,nao,nao');

    expect(aiExportRows($markdown, 'Planejamento de 2026: totais por mês'))
        ->toHaveCount(12)
        ->toContain('2026-07,8000.00,2900.00,5100.00,900.00');
});

it('nao inclui dados de outro usuario', function (): void {
    $user = User::factory()->create();
    $otherCard = Card::factory()->for(User::factory())->create(['name' => 'Cartão Alheio']);
    aiExportPurchase($otherCard, ['description' => 'Compra alheia'], ['2026-08-10'], 100_00);
    CashPurchase::factory()->for($otherCard)->create(['description' => 'Gasto alheio']);
    BudgetLine::factory()->for($otherCard->user)->create(['name' => 'Linha alheia']);

    expect(aiExportFor($user))
        ->not->toContain('Cartão Alheio')
        ->not->toContain('Compra alheia')
        ->not->toContain('Gasto alheio')
        ->not->toContain('Linha alheia');
});
