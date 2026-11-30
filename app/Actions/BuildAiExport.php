<?php

namespace App\Actions;

use App\Enums\BudgetLineKind;
use App\Models\Card;
use App\Models\CashPurchase;
use App\Models\Installment;
use App\Models\Purchase;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use RuntimeException;

class BuildAiExport
{
    public function __construct(private BuildAnnualPlan $buildAnnualPlan) {}

    /**
     * Um unico documento Markdown com tudo o que o usuario lancou, feito para
     * ser colado ou anexado num chat de IA. Por isso o formato difere dos CSVs
     * de planilha: datas ISO e ponto decimal, que um modelo le sem ambiguidade,
     * e um preambulo explicando as regras do app que os numeros sozinhos nao
     * contam. Nome e e-mail do usuario ficam de fora de proposito.
     */
    public function handle(User $user, CarbonImmutable $today): string
    {
        $cards = $user->cards()->orderBy('name')->orderBy('id')->get();

        $purchases = Purchase::query()
            ->forUser($user)
            ->with(['card', 'installments'])
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->get();

        $cashPurchases = CashPurchase::query()
            ->forUser($user)
            ->with('card')
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->get();

        $plan = $this->buildAnnualPlan->handle($user, $today->year);

        return implode("\n\n", [
            '# Meus Parcelamentos: dados para análise',
            $this->preamble($today),
            $this->section('Cartões', $this->cardsCsv($cards, $purchases, $today)),
            $this->section('Compras parceladas', $this->purchasesCsv($purchases, $today)),
            $this->section('Parcelas por mês e cartão', $this->installmentsByMonthCsv($purchases)),
            $this->section('Compras à vista', $this->cashPurchasesCsv($cashPurchases)),
            $this->section("Planejamento de {$plan['year']}: linhas", $this->planLinesCsv($plan)),
            $this->section("Planejamento de {$plan['year']}: totais por mês", $this->planTotalsCsv($plan)),
        ])."\n";
    }

    private function preamble(CarbonImmutable $today): string
    {
        return <<<MARKDOWN
        Exportado em {$today->toDateString()}. Valores em reais (BRL) com ponto decimal. Datas em AAAA-MM-DD e meses em AAAA-MM.

        ## Como ler

        - Compra parcelada: compra no cartão de crédito dividida em parcelas mensais. O app não registra o pagamento de cada parcela: a parcela conta como paga quando o vencimento é anterior à data da exportação.
        - Parcelas por mês e cartão: soma das parcelas que vencem em cada mês, passadas e futuras. É o compromisso já assumido, não a fatura inteira.
        - Compra à vista: gasto avulso importado da fatura, cobrado de uma vez no mês de `mes_fatura`. Não entra nas parcelas nem no planejamento.
        - Planejamento: grade mensal do ano corrente. `Entrada` é renda, `Saída` é despesa fixa e `Cartão` é o valor da fatura do cartão no mês: a soma das parcelas ou, quando `valor_digitado` é `sim`, um valor informado à mão. `pago` indica se o mês foi marcado como pago.
        - Categoria vazia significa gasto ainda não classificado.
        MARKDOWN;
    }

    private function section(string $title, string $csv): string
    {
        return "## {$title}\n\n```csv\n{$csv}```";
    }

    /**
     * @param  Collection<int, Card>  $cards
     * @param  Collection<int, Purchase>  $purchases
     */
    private function cardsCsv(Collection $cards, Collection $purchases, CarbonImmutable $today): string
    {
        $openByCard = $purchases
            ->groupBy('card_id')
            ->map(fn (Collection $ofCard): int => $ofCard->sum(
                fn (Purchase $purchase): int => $this->openInstallments($purchase, $today)->sum('amount_cents'),
            ));

        return $this->csv(
            ['cartao', 'bandeira', 'limite', 'dia_fechamento', 'dia_vencimento', 'saldo_parcelado_em_aberto'],
            $cards->map(fn (Card $card): array => [
                $this->cardLabel($card),
                $card->brand->label(),
                $this->money($card->credit_limit_cents),
                (string) $card->closing_day,
                (string) $card->due_day,
                $this->money($openByCard[$card->id] ?? 0),
            ]),
        );
    }

    /**
     * @param  Collection<int, Purchase>  $purchases
     */
    private function purchasesCsv(Collection $purchases, CarbonImmutable $today): string
    {
        return $this->csv(
            [
                'data_compra', 'cartao', 'descricao', 'estabelecimento', 'categoria', 'observacao',
                'valor_total', 'parcelas', 'parcelas_pagas', 'saldo_em_aberto', 'primeiro_vencimento', 'ultimo_vencimento',
            ],
            $purchases->map(function (Purchase $purchase) use ($today): array {
                $open = $this->openInstallments($purchase, $today);

                return [
                    $purchase->purchased_at->toDateString(),
                    $this->cardLabel($purchase->card),
                    $purchase->description,
                    $purchase->merchant ?? '',
                    $purchase->category?->label() ?? '',
                    $purchase->notes ?? '',
                    $this->money($purchase->total_amount_cents),
                    (string) $purchase->installments_count,
                    (string) ($purchase->installments->count() - $open->count()),
                    $this->money($open->sum('amount_cents')),
                    $purchase->installments->first()?->due_date->toDateString() ?? '',
                    $purchase->installments->last()?->due_date->toDateString() ?? '',
                ];
            }),
        );
    }

    /**
     * @param  Collection<int, Purchase>  $purchases
     */
    private function installmentsByMonthCsv(Collection $purchases): string
    {
        $totals = [];

        foreach ($purchases as $purchase) {
            $card = $this->cardLabel($purchase->card);

            foreach ($purchase->installments as $installment) {
                $key = $installment->due_date->format('Y-m')."\0".$card;
                $totals[$key] = ($totals[$key] ?? 0) + $installment->amount_cents;
            }
        }

        ksort($totals);

        return $this->csv(
            ['mes', 'cartao', 'total_parcelas'],
            collect($totals)->map(fn (int $cents, string $key): array => [...explode("\0", $key), $this->money($cents)]),
        );
    }

    /**
     * @param  Collection<int, CashPurchase>  $cashPurchases
     */
    private function cashPurchasesCsv(Collection $cashPurchases): string
    {
        return $this->csv(
            ['data_compra', 'mes_fatura', 'cartao', 'descricao', 'categoria', 'valor'],
            $cashPurchases->map(fn (CashPurchase $purchase): array => [
                $purchase->purchased_at->toDateString(),
                $purchase->billed_at->format('Y-m'),
                $this->cardLabel($purchase->card),
                $purchase->description,
                $purchase->category?->label() ?? '',
                $this->money($purchase->amount_cents),
            ]),
        );
    }

    /**
     * @param  array{months: array<int, string>, cards: array<int, array{name: string, last_four_digits: string, months: array<string, array{override_cents: int|null, effective_cents: int, paid: bool}>}>, lines: array<int, array{kind: string, name: string, months: array<string, array{amount_cents: int|null, effective_cents: int, paid: bool}>}>}  $plan
     */
    private function planLinesCsv(array $plan): string
    {
        $rows = [];

        foreach ($plan['months'] as $month) {
            foreach ($plan['lines'] as $line) {
                $cell = $line['months'][$month];

                $rows[] = [
                    $month,
                    BudgetLineKind::from($line['kind'])->label(),
                    $line['name'],
                    $this->money($cell['effective_cents']),
                    $this->yesNo($cell['amount_cents'] !== null),
                    $this->yesNo($cell['paid']),
                ];
            }

            foreach ($plan['cards'] as $card) {
                $cell = $card['months'][$month];

                $rows[] = [
                    $month,
                    'Cartão',
                    "{$card['name']} •••• {$card['last_four_digits']}",
                    $this->money($cell['effective_cents']),
                    $this->yesNo($cell['override_cents'] !== null),
                    $this->yesNo($cell['paid']),
                ];
            }
        }

        return $this->csv(['mes', 'tipo', 'nome', 'valor', 'valor_digitado', 'pago'], $rows);
    }

    /**
     * @param  array{totals: array<string, array{income_cents: int, expense_cents: int, balance_cents: int, unpaid_cents: int}>}  $plan
     */
    private function planTotalsCsv(array $plan): string
    {
        return $this->csv(
            ['mes', 'entradas', 'saidas', 'saldo', 'saidas_nao_pagas'],
            collect($plan['totals'])->map(fn (array $totals, string $month): array => [
                $month,
                $this->money($totals['income_cents']),
                $this->money($totals['expense_cents']),
                $this->money($totals['balance_cents']),
                $this->money($totals['unpaid_cents']),
            ]),
        );
    }

    /**
     * @return Collection<int, Installment>
     */
    private function openInstallments(Purchase $purchase, CarbonImmutable $today): Collection
    {
        return $purchase->installments->filter(
            fn (Installment $installment): bool => $installment->due_date->startOfDay()->greaterThanOrEqualTo($today->startOfDay()),
        );
    }

    private function cardLabel(Card $card): string
    {
        return "{$card->name} •••• {$card->last_four_digits}";
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    private function yesNo(bool $value): string
    {
        return $value ? 'sim' : 'nao';
    }

    /**
     * @param  array<int, string>  $header
     * @param  iterable<array<int, string>>  $rows
     */
    private function csv(array $header, iterable $rows): string
    {
        $handle = fopen('php://memory', 'w+b');

        if ($handle === false) {
            throw new RuntimeException('Não foi possível abrir o buffer do CSV.');
        }

        fputcsv($handle, $header, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }
}
