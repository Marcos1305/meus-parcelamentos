<?php

namespace App\Actions;

use App\Enums\ExpenseCategory;
use App\Models\CashPurchase;
use App\Models\Installment;
use App\Models\Purchase;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * @phpstan-type SpendingEntry array{id: int, kind: string, description: string, amount_cents: int, purchased_at: string, installment_label: string|null, category: string|null, category_is_manual: bool, card_name: string}
 * @phpstan-type SpendingRow array{date: CarbonImmutable, category: ExpenseCategory|null, amount_cents: int, entry: SpendingEntry}
 * @phpstan-type CategoryTotal array{category: string, label: string, color: string, total_cents: int}
 */
class BuildSpendingBreakdown
{
    /**
     * Chave sintetica usada para o balde "sem categoria" dentro dos mesmos
     * mapas que carregam as categorias reais (categories() e series()). Nao e
     * um valor de ExpenseCategory: precisa ser distinta de qualquer case do
     * enum para nao colidir, e nunca e aceita pela validacao de PATCH de
     * categoria (UpdateExpenseCategoryRequest), entao nao ha risco de o
     * usuario "escolher" este balde pelo seletor manual.
     *
     * Publica porque o controller precisa dela para validar o filtro de
     * categoria vindo da URL (?categorias=) contra a mesma lista de chaves
     * aceitas aqui, em vez de duplicar o literal 'sem-categoria' em outro
     * arquivo.
     */
    public const UNCATEGORIZED_CATEGORY = 'sem-categoria';

    /**
     * Colunas ordenaveis da lista, na nomenclatura em portugues que a tela de
     * gastos ja usa na url (mes, categorias, busca).
     */
    public const array SORTABLE_COLUMNS = ['descricao', 'cartao', 'data', 'valor', 'categoria'];

    private const UNCATEGORIZED_LABEL = 'Sem categoria';

    /**
     * Cinza neutro, sem variante clara/escura: mesmo hex do papel "muted /
     * axis" da skill dataviz (fora da paleta categorica das treze cores reais
     * de ExpenseCategory, escolhida para maximizar distancia perceptual entre
     * categorias). Croma baixo o suficiente para nao competir como se fosse
     * uma 14a categoria — o objetivo e o oposto: ler como "nao classificado",
     * nao como identidade.
     */
    private const UNCATEGORIZED_COLOR = '#898781';

    /**
     * Sem periodo, vale o regime de caixa: o mes de um gasto e o mes em que a
     * fatura o cobrou. Para a compra a vista isso e o billed_at, gravado na
     * importacao; para a parcelada e o vencimento da parcela. Usar a data da
     * compra para uma e o vencimento para a outra erraria os dois meses na
     * virada do ano.
     *
     * Com periodo ($from e $until), vale a data da compra, como no export CSV:
     * o billed_at e o vencimento da fatura, entao um intervalo por dia sobre
     * ele so escolheria faturas inteiras. A compra parcelada entra uma vez,
     * com o valor total, porque a compra aconteceu uma vez, naquele dia. Por
     * isso o total de um periodo nao fecha com a soma dos meses equivalentes
     * no regime de caixa. A serie do grafico passa a cobrir os meses do
     * periodo, agrupados pela mesma data da compra.
     *
     * Os dois modos viram a mesma lista de linhas (data, categoria, valor,
     * entrada da lista), e todo o resto — somas por categoria, serie,
     * lista, filtro e busca — enxerga so essa lista. E isso que mantem as
     * regras abaixo iguais nos dois modos.
     *
     * O balde "sem categoria" entra em categories() e months() como qualquer
     * outro membro da soma, nao como excecao: caso contrario o total exibido
     * fica menor que o total real por exatamente o que ainda nao foi
     * classificado, e isso e indistinguivel de uma queda de gasto de verdade
     * no grafico.
     *
     * O filtro de categoria (categoryFilter) restringe os quatro blocos de
     * saida (categories, months, entries e o par uncategorized_*) ao mesmo
     * subconjunto: as linhas sao filtradas uma unica vez antes de alimentar os
     * mesmos metodos usados no caminho sem filtro. E assim que a garantia de
     * reconciliacao (barras + balde fecham o total exibido) se mantem
     * verdadeira tambem sob filtro — o "total exibido" passa a ser o total do
     * subconjunto filtrado.
     *
     * available_categories nao usa as linhas filtradas: ele lista as
     * categorias com gasto no mes (ou periodo) a partir das linhas originais,
     * para que os chips de filtro da tela ofereçam todas as opcoes, nao so as
     * que sobrevivem ao filtro atual (senao o usuario nunca conseguiria
     * ampliar a selecao). A excecao e a categoria hoje filtrada que zerou: ela
     * e adicionada de volta com total zero para o usuario conseguir
     * desmarca-la.
     *
     * A busca livre e a excecao deliberada a tudo isso: ela entra so em
     * entries(). O filtro de categoria e uma particao do gasto — as fatias
     * somam o subconjunto e a reconciliacao segue verdadeira. A busca e uma
     * lente sobre a lista: um grafico que muda a cada tecla digitada nao
     * comunica nada, e o "total do mes" deixaria de ser o total do mes.
     *
     * @param  array<int, string>  $categoryFilter  chaves ja validadas pelo controller (ExpenseCategory::values() + self::UNCATEGORIZED_CATEGORY); vazio significa "todas"
     * @param  string  $search  termo livre casado contra a descricao; vazio significa "sem busca"
     * @param  string  $sort  coluna de ordenacao ja validada pelo controller (self::SORTABLE_COLUMNS)
     * @param  string  $direction  'asc' ou 'desc', ja validada pelo controller
     * @param  CarbonImmutable|null  $from  inicio do periodo, inclusivo; informado junto com $until ou nenhum dos dois
     * @param  CarbonImmutable|null  $until  fim do periodo, inclusivo
     * @return array{
     *   month: string,
     *   period: array{from: string, until: string}|null,
     *   categories: array<int, CategoryTotal>,
     *   months: array<int, array{month: string, totals: array<string, int>}>,
     *   entries: array<int, SpendingEntry>,
     *   uncategorized_count: int,
     *   uncategorized_total_cents: int,
     *   uncategorized_color: string,
     *   active_categories: array<int, string>,
     *   available_categories: array<int, CategoryTotal>,
     *   search: string,
     *   sort: string,
     *   direction: string,
     * }
     */
    public function handle(
        User $user,
        CarbonImmutable $month,
        int $months = 12,
        array $categoryFilter = [],
        string $search = '',
        string $sort = 'valor',
        string $direction = 'desc',
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $until = null,
    ): array {
        $start = $month->startOfMonth();

        if ($from !== null && $until !== null) {
            $focusStart = $from->startOfDay();
            $focusEnd = $until->endOfDay();
            $seriesStart = $from->startOfMonth();
            $seriesMonths = (int) $seriesStart->diffInMonths($until->startOfMonth()) + 1;
            $rows = $this->rowsByPurchaseDate($user, $focusStart, $focusEnd);
        } else {
            $focusStart = $start;
            $focusEnd = $start->endOfMonth();
            $seriesStart = $start->subMonths($months - 1);
            $seriesMonths = $months;
            $rows = $this->rowsByBillingDate($user, $seriesStart, $focusEnd);
        }

        $filteredRows = $categoryFilter === []
            ? $rows
            : array_values(array_filter(
                $rows,
                fn (array $row): bool => in_array($row['category']->value ?? self::UNCATEGORIZED_CATEGORY, $categoryFilter, true),
            ));

        $focusRows = $this->between($filteredRows, $focusStart, $focusEnd);
        $uncategorizedRows = array_filter($focusRows, fn (array $row): bool => $row['category'] === null);

        return [
            'month' => $start->format('Y-m'),
            'period' => $from !== null && $until !== null
                ? ['from' => $from->toDateString(), 'until' => $until->toDateString()]
                : null,
            'categories' => $this->categories($focusRows),
            'months' => $this->series($filteredRows, $seriesStart, $seriesMonths),
            'entries' => $this->entries($focusRows, $search, $sort, $direction),
            'uncategorized_count' => count($uncategorizedRows),
            'uncategorized_total_cents' => array_sum(array_column($uncategorizedRows, 'amount_cents')),
            'uncategorized_color' => self::UNCATEGORIZED_COLOR,
            'active_categories' => $categoryFilter,
            'available_categories' => $this->availableCategories($this->between($rows, $focusStart, $focusEnd), $categoryFilter),
            'search' => $search,
            'sort' => $sort,
            'direction' => $direction,
        ];
    }

    /**
     * Regime de caixa: a vista pelo billed_at, parcelada pela parcela que
     * vence no mes.
     *
     * @return array<int, SpendingRow>
     */
    private function rowsByBillingDate(User $user, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $cash = CashPurchase::query()
            ->forUser($user)
            ->with('card:id,name')
            ->whereDate('billed_at', '>=', $from->toDateString())
            ->whereDate('billed_at', '<=', $until->toDateString())
            ->get()
            ->map(fn (CashPurchase $purchase): array => $this->cashRow($purchase, $purchase->billed_at));

        $installments = Installment::query()
            ->forUser($user)
            ->with('purchase:id,card_id,description,installments_count,category,category_is_manual', 'purchase.card:id,name')
            ->whereDate('due_date', '>=', $from->toDateString())
            ->whereDate('due_date', '<=', $until->toDateString())
            ->get()
            ->map(function (Installment $installment): array {
                $purchase = $installment->purchase;

                return [
                    'date' => $installment->due_date,
                    'category' => $purchase->category,
                    'amount_cents' => $installment->amount_cents,
                    'entry' => [
                        'id' => $purchase->id,
                        'kind' => 'purchase',
                        'description' => $purchase->description,
                        'amount_cents' => $installment->amount_cents,
                        'purchased_at' => $installment->due_date->toDateString(),
                        'installment_label' => "{$installment->number}/{$purchase->installments_count}",
                        'category' => $purchase->category?->value,
                        'category_is_manual' => $purchase->category_is_manual,
                        'card_name' => $purchase->card->name,
                    ],
                ];
            });

        return [...$cash->all(), ...$installments->all()];
    }

    /**
     * Data da compra: a vista pelo purchased_at e a parcelada inteira, pelo
     * valor total, no dia em que foi comprada.
     *
     * @return array<int, SpendingRow>
     */
    private function rowsByPurchaseDate(User $user, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $cash = CashPurchase::query()
            ->forUser($user)
            ->with('card:id,name')
            ->whereDate('purchased_at', '>=', $from->toDateString())
            ->whereDate('purchased_at', '<=', $until->toDateString())
            ->get()
            ->map(fn (CashPurchase $purchase): array => $this->cashRow($purchase, $purchase->purchased_at));

        $purchases = Purchase::query()
            ->forUser($user)
            ->with('card:id,name')
            ->whereDate('purchased_at', '>=', $from->toDateString())
            ->whereDate('purchased_at', '<=', $until->toDateString())
            ->get()
            ->map(fn (Purchase $purchase): array => [
                'date' => $purchase->purchased_at,
                'category' => $purchase->category,
                'amount_cents' => $purchase->total_amount_cents,
                'entry' => [
                    'id' => $purchase->id,
                    'kind' => 'purchase',
                    'description' => $purchase->description,
                    'amount_cents' => $purchase->total_amount_cents,
                    'purchased_at' => $purchase->purchased_at->toDateString(),
                    'installment_label' => "{$purchase->installments_count}x",
                    'category' => $purchase->category?->value,
                    'category_is_manual' => $purchase->category_is_manual,
                    'card_name' => $purchase->card->name,
                ],
            ]);

        return [...$cash->all(), ...$purchases->all()];
    }

    /**
     * @return SpendingRow
     */
    private function cashRow(CashPurchase $purchase, CarbonImmutable $date): array
    {
        return [
            'date' => $date,
            'category' => $purchase->category,
            'amount_cents' => $purchase->amount_cents,
            'entry' => [
                'id' => $purchase->id,
                'kind' => 'cash',
                'description' => $purchase->description,
                'amount_cents' => $purchase->amount_cents,
                'purchased_at' => $purchase->purchased_at->toDateString(),
                'installment_label' => null,
                'category' => $purchase->category?->value,
                'category_is_manual' => $purchase->category_is_manual,
                'card_name' => $purchase->card->name,
            ],
        ];
    }

    /**
     * @param  array<int, SpendingRow>  $rows
     * @return array<int, SpendingRow>
     */
    private function between(array $rows, CarbonImmutable $from, CarbonImmutable $until): array
    {
        return array_values(array_filter(
            $rows,
            fn (array $row): bool => $row['date']->betweenIncluded($from, $until),
        ));
    }

    /**
     * Opcoes dos chips de filtro: as categorias com gasto (calculadas sem
     * filtro), acrescidas de qualquer categoria do filtro atual que nao tenha
     * sobrado nessa lista porque zerou. Sem essa excecao, trocar de mes com um
     * filtro ativo poderia fazer o chip selecionado sumir da tela e o usuario
     * ficaria sem forma de desmarca-lo.
     *
     * @param  array<int, SpendingRow>  $rows
     * @param  array<int, string>  $categoryFilter
     * @return array<int, CategoryTotal>
     */
    private function availableCategories(array $rows, array $categoryFilter): array
    {
        $options = $this->categories($rows);

        $present = array_column($options, 'category');

        foreach ($categoryFilter as $value) {
            if (in_array($value, $present, true)) {
                continue;
            }

            $options[] = [
                'category' => $value,
                'label' => $value === self::UNCATEGORIZED_CATEGORY ? self::UNCATEGORIZED_LABEL : ExpenseCategory::from($value)->label(),
                'color' => $value === self::UNCATEGORIZED_CATEGORY ? self::UNCATEGORIZED_COLOR : ExpenseCategory::from($value)->color(),
                'total_cents' => 0,
            ];
        }

        return $options;
    }

    /**
     * A lista traz so as categorias com gasto: uma barra de zero nao comunica
     * nada e polui a legenda. O balde "sem categoria" segue a mesma regra — so
     * aparece quando ha algo nao classificado — mas entra na mesma soma e no
     * mesmo arsort das categorias reais, e nao num ramo a parte, para que a
     * barra ordenada por valor continue batendo com o total de verdade.
     *
     * @param  array<int, SpendingRow>  $rows
     * @return array<int, CategoryTotal>
     */
    private function categories(array $rows): array
    {
        $totals = $this->totalsByCategory($rows);

        arsort($totals);

        return array_map(
            fn (string $value, int $totalCents): array => [
                'category' => $value,
                'label' => $value === self::UNCATEGORIZED_CATEGORY ? self::UNCATEGORIZED_LABEL : ExpenseCategory::from($value)->label(),
                'color' => $value === self::UNCATEGORIZED_CATEGORY ? self::UNCATEGORIZED_COLOR : ExpenseCategory::from($value)->color(),
                'total_cents' => $totalCents,
            ],
            array_keys($totals),
            $totals,
        );
    }

    /**
     * O balde "sem categoria" entra em totals() sob a chave
     * self::UNCATEGORIZED_CATEGORY, junto das categorias reais: e assim que o
     * grafico empilhado recebe a altura certa mesmo quando parte do mes ainda
     * nao foi classificada, em vez de renderizar esse mes como se fosse mais
     * barato que os vizinhos.
     *
     * @param  array<int, SpendingRow>  $rows
     * @return array<int, array{month: string, totals: array<string, int>}>
     */
    private function series(array $rows, CarbonImmutable $seriesStart, int $months): array
    {
        return array_map(
            function (int $offset) use ($rows, $seriesStart): array {
                $month = $seriesStart->addMonths($offset);

                return [
                    'month' => $month->format('Y-m'),
                    'totals' => $this->totalsByCategory($this->between($rows, $month, $month->endOfMonth())),
                ];
            },
            range(0, $months - 1),
        );
    }

    /**
     * @param  array<int, SpendingRow>  $rows
     * @return array<string, int>
     */
    private function totalsByCategory(array $rows): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $key = $row['category']->value ?? self::UNCATEGORIZED_CATEGORY;
            $totals[$key] = ($totals[$key] ?? 0) + $row['amount_cents'];
        }

        return $totals;
    }

    /**
     * As colunas de texto comparam com strcasecmp: insensivel a maiusculas,
     * mas sem ordenacao natural. E o mesmo criterio do Historico, que ordena
     * com `lower()` no SQL — la a paginacao no servidor obriga a ordenacao a
     * acontecer no banco, e o SQLite nao faz ordenacao natural. A alternativa
     * seria manter as duas telas divergindo na mesma pergunta ("ordene por
     * nome"): "Item 10" antes de "Item 2" numa, depois na outra, sem o
     * usuario ter como saber qual tela usa qual regra.
     *
     * @param  array<int, SpendingRow>  $rows
     * @param  string  $search  termo ja normalizado pelo controller; vazio significa "sem busca"
     * @param  string  $sort  coluna de ordenacao (self::SORTABLE_COLUMNS); em 'categoria', o gasto sem
     *                        categoria vai sempre para o fim da lista, em asc e em desc — ver compareCategories()
     * @param  string  $direction  'asc' ou 'desc'
     * @return array<int, SpendingEntry>
     */
    private function entries(array $rows, string $search = '', string $sort = 'valor', string $direction = 'desc'): array
    {
        $entries = array_column($rows, 'entry');

        if ($search !== '') {
            $needle = mb_strtolower($search);

            $entries = array_values(array_filter(
                $entries,
                fn (array $entry): bool => str_contains(mb_strtolower($entry['description']), $needle),
            ));
        }

        $signal = $direction === 'asc' ? 1 : -1;

        usort($entries, function (array $a, array $b) use ($sort, $signal): int {
            if ($sort === 'categoria') {
                return $this->compareCategories($a['category'], $b['category'], $signal);
            }

            return $signal * match ($sort) {
                'descricao' => strcasecmp($a['description'], $b['description']),
                'cartao' => strcasecmp($a['card_name'], $b['card_name']),
                'data' => strcmp($a['purchased_at'], $b['purchased_at']),
                default => $a['amount_cents'] <=> $b['amount_cents'],
            };
        });

        return $entries;
    }

    /**
     * A ausencia de categoria e decidida antes do sinal de direcao: "sem
     * categoria" nao e um nome que pertenca ao alfabeto, e sim o que ainda
     * falta classificar, entao fica sempre no fim da lista — em asc e em
     * desc — em vez de trocar de lado junto com as categorias reais quando o
     * usuario inverte a ordenacao. O sinal so entra na comparacao entre dois
     * rotulos de categoria de verdade.
     *
     * Os rotulos comparam com strcasecmp pela mesma razao das demais colunas
     * de texto de entries(): uma unica regra de comparacao de texto no app.
     */
    private function compareCategories(?string $a, ?string $b, int $signal): int
    {
        if ($a === null || $b === null) {
            return ($a === null ? 1 : 0) <=> ($b === null ? 1 : 0);
        }

        return $signal * strcasecmp(
            ExpenseCategory::from($a)->label(),
            ExpenseCategory::from($b)->label(),
        );
    }
}
