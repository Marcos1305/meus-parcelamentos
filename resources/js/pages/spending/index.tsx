import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { CategoryBreakdownChart } from '@/components/category-breakdown-chart';
import { CategoryFilterChips } from '@/components/category-filter-chips';
import { CategoryTrendChart } from '@/components/category-trend-chart';
import { EmptyState } from '@/components/empty-state';
import { SortableHeader } from '@/components/sortable-header';
import type { SortDirection } from '@/components/sortable-header';
import { SpendingExportDialog } from '@/components/spending-export-dialog';
import { SpendingPeriodFilter } from '@/components/spending-period-filter';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatBRL, formatDate, formatMonthLabel } from '@/lib/currency';
import { monthBounds } from '@/lib/period';
import spending from '@/routes/spending';
import type {
    ExpenseCategoryOption,
    SpendingBreakdown,
    SpendingEntry,
    SpendingPeriod,
} from '@/types';
import { UNCATEGORIZED_CATEGORY_KEY } from '@/types/parcelamentos';

const NO_CATEGORY = UNCATEGORIZED_CATEGORY_KEY;

type SpendingProps = {
    breakdown: SpendingBreakdown;
    categories: ExpenseCategoryOption[];
};

function shiftMonth(month: string, delta: number): string {
    const [year, monthNumber] = month.split('-').map(Number);
    const shifted = new Date(Date.UTC(year, monthNumber - 1 + delta, 1));

    return `${shifted.getUTCFullYear()}-${String(shifted.getUTCMonth() + 1).padStart(2, '0')}`;
}

function categoryRoute(entry: SpendingEntry): string {
    return entry.kind === 'cash'
        ? spending.cashCategory(entry.id).url
        : spending.purchaseCategory(entry.id).url;
}

const SPENDING_SORT_DEFAULTS: Record<string, SortDirection> = {
    descricao: 'asc',
    cartao: 'asc',
    data: 'desc',
    valor: 'desc',
    categoria: 'asc',
};

type SpendingQueryState = {
    month: string;
    period: SpendingPeriod | null;
    categories: string[];
    search: string;
    sort: string;
    direction: SortDirection;
};

/**
 * Mes, periodo, filtro de categoria, busca e ordenacao vivem juntos na url e
 * cada um sobrevive a troca dos outros: navegar de mes preserva `categorias`,
 * `busca` e a ordenacao, e marcar/desmarcar um chip preserva `mes`, o
 * periodo, `busca` e a ordenacao. O `mes` segue na url com o periodo ativo
 * para que "voltar ao mes" volte ao mes de antes. Omitir `categorias` e
 * `busca` quando vazios (em vez de mandar uma string vazia), e
 * `ordem`/`direcao` quando sao o default valor/desc, mantem a url limpa no
 * caso comum de "sem filtro, sem ordenacao custom".
 */
function spendingQuery({
    month: targetMonth,
    period,
    categories: activeCategories,
    search,
    sort,
    direction,
}: SpendingQueryState): Record<string, string> {
    const query: Record<string, string> = { mes: targetMonth };

    if (period !== null) {
        query.de = period.from;
        query.ate = period.until;
    }

    if (activeCategories.length > 0) {
        query.categorias = activeCategories.join(',');
    }

    if (search !== '') {
        query.busca = search;
    }

    if (sort !== 'valor' || direction !== 'desc') {
        query.ordem = sort;
        query.direcao = direction;
    }

    return query;
}

export default function Spending({ breakdown, categories }: SpendingProps) {
    const {
        month,
        period,
        entries,
        uncategorized_count: uncategorizedCount,
        uncategorized_total_cents: uncategorizedTotalCents,
        uncategorized_color: uncategorizedColor,
        active_categories: activeCategories,
        available_categories: availableCategories,
        search,
        sort,
        direction,
    } = breakdown;

    const isFiltered = activeCategories.length > 0;
    const scopeLabel = period === null ? 'mês' : 'período';
    const queryState: SpendingQueryState = {
        month,
        period,
        categories: activeCategories,
        search,
        sort,
        direction,
    };
    // Sob busca a lista pode estar vazia com o mes cheio: o backend estreita
    // so `entries` e preserva `categories` e os `uncategorized_*` do mes
    // inteiro. Quem decide se o grafico de categorias e o alerta de "sem
    // categoria" aparecem e o mes ter gasto, nao a lista ter linha — senao a
    // tela se contradiz, escondendo o grafico logo abaixo de um estado vazio
    // que promete "os graficos continuam mostrando o mes inteiro".
    const monthHasSpending =
        breakdown.categories.length > 0 || uncategorizedCount > 0;
    const filteredTotalCents = breakdown.categories.reduce(
        (sum, category) => sum + category.total_cents,
        0,
    );
    // A trilha do grafico de 12 meses so mostra o balde "sem categoria"
    // quando ele nao foi excluido por um filtro ativo: caso contrario a serie
    // ficaria sempre zerada e so poluiria a legenda.
    const trendCategories = isFiltered
        ? categories.filter((category) =>
              activeCategories.includes(category.value),
          )
        : categories;
    const includeUncategorizedInTrend =
        !isFiltered || activeCategories.includes(NO_CATEGORY);

    const visiblePeriod = period ?? monthBounds(month);

    const [term, setTerm] = useState(search);

    // O termo aparado e o que vai para a url em qualquer caminho de
    // navegacao: o `trim()` do PHP remove so " \t\n\r\0\x0B" enquanto o do JS
    // remove tambem espaco Unicode (NBSP e parentes, corriqueiros ao colar
    // nome de estabelecimento de uma pagina web). Mandar o valor bruto faria
    // o servidor devolver um `search` que a guarda do debounce nunca
    // igualaria, e o efeito dispararia sem fim, uma requisicao a cada 300ms.
    const trimmedTerm = term.trim();

    // `active_categories` chega como array novo a cada resposta do Inertia.
    // Guardar a versao corrente num ref deixa o efeito da busca depender so
    // de valores primitivos: fosse o array, cada resposta reagendaria o
    // debounce.
    const activeCategoriesRef = useRef(activeCategories);
    const periodRef = useRef(period);

    useEffect(() => {
        activeCategoriesRef.current = activeCategories;
        periodRef.current = period;
    });

    const searchTimer = useRef<ReturnType<typeof setTimeout> | undefined>(
        undefined,
    );

    // Debounce de 300ms, mesma razao do Historico: sem ele cada tecla vira
    // uma requisicao e a lista pisca.
    useEffect(() => {
        if (trimmedTerm === search) {
            return;
        }

        const timer = setTimeout(() => {
            router.get(
                spending.index({
                    query: spendingQuery({
                        month,
                        period: periodRef.current,
                        categories: activeCategoriesRef.current,
                        search: trimmedTerm,
                        sort,
                        direction,
                    }),
                }).url,
                {},
                { preserveState: true, replace: true },
            );
        }, 300);

        searchTimer.current = timer;

        return () => clearTimeout(timer);
    }, [trimmedTerm, search, month, sort, direction]);

    // Os filtros, o mes e a ordenacao desta tela navegam por <Link>, sem
    // handler onde encaixar o cancelamento — por isso o timer pendente e
    // cancelado no evento `before` do router. Sem isso, o timer dispararia
    // 300ms depois do clique montado com o estado anterior a ele e o Inertia
    // cancelaria a visita recem-iniciada: o que se perde e o clique do
    // usuario. Prefetch (as setas de mes) e escrita ficam de fora: nenhum dos
    // dois substitui a busca que o usuario acabou de digitar.
    useEffect(
        () =>
            router.on('before', (event) => {
                const { prefetch, method } = event.detail.visit;

                if (!prefetch && method === 'get') {
                    clearTimeout(searchTimer.current);
                }
            }),
        [],
    );

    function spendingHref(overrides: Partial<SpendingQueryState>): string {
        return spending.index({
            query: spendingQuery({
                ...queryState,
                search: trimmedTerm,
                ...overrides,
            }),
        }).url;
    }

    function goToMonth(target: string) {
        return spendingHref({ month: target });
    }

    function toggleCategoryFilter(category: string): string {
        const next = activeCategories.includes(category)
            ? activeCategories.filter((value) => value !== category)
            : [...activeCategories, category];

        return spendingHref({ categories: next });
    }

    function sortHref(column: string) {
        const next: SortDirection =
            sort === column
                ? direction === 'asc'
                    ? 'desc'
                    : 'asc'
                : (SPENDING_SORT_DEFAULTS[column] ?? 'asc');

        return spendingHref({ sort: column, direction: next });
    }

    function changeCategory(entry: SpendingEntry, value: string) {
        router.patch(
            categoryRoute(entry),
            { category: value === NO_CATEGORY ? null : value },
            { preserveScroll: true, preserveState: true },
        );
    }

    function categorizeAutomatically() {
        router.post(spending.categorize().url, {}, { preserveScroll: true });
    }

    return (
        <>
            <Head title="Gastos" />

            <div className="space-y-6 p-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Gastos
                    </h1>

                    <div className="flex flex-wrap items-center gap-3">
                        <SpendingExportDialog defaultPeriod={visiblePeriod} />

                        {period === null && (
                            <div className="flex items-center gap-1">
                                <Button variant="outline" size="icon" asChild>
                                    <Link
                                        href={goToMonth(shiftMonth(month, -1))}
                                        prefetch
                                        aria-label="Mês anterior"
                                    >
                                        ‹
                                    </Link>
                                </Button>
                                <span className="min-w-36 text-center text-sm font-medium capitalize">
                                    {formatMonthLabel(month)}
                                </span>
                                <Button variant="outline" size="icon" asChild>
                                    <Link
                                        href={goToMonth(shiftMonth(month, 1))}
                                        prefetch
                                        aria-label="Próximo mês"
                                    >
                                        ›
                                    </Link>
                                </Button>
                            </div>
                        )}
                    </div>
                </div>

                <SpendingPeriodFilter
                    key={`${visiblePeriod.from}-${visiblePeriod.until}`}
                    defaultPeriod={visiblePeriod}
                    isActive={period !== null}
                    hrefFor={(next) => spendingHref({ period: next })}
                    clearHref={spendingHref({ period: null })}
                />

                <CategoryFilterChips
                    options={availableCategories}
                    active={activeCategories}
                    hrefFor={toggleCategoryFilter}
                />

                <Input
                    value={term}
                    onChange={(event) => setTerm(event.target.value)}
                    placeholder="Buscar por descrição"
                    aria-label="Buscar gastos"
                    className="w-[320px]"
                />

                {entries.length === 0 && (
                    <EmptyState
                        title={
                            search !== ''
                                ? 'Nenhum gasto casa com a busca'
                                : isFiltered
                                  ? 'Nenhum gasto nas categorias selecionadas'
                                  : `Nenhum gasto neste ${scopeLabel}`
                        }
                        description={
                            search !== ''
                                ? `Os gráficos continuam mostrando o ${scopeLabel} inteiro. Limpe a busca para ver a lista completa.`
                                : isFiltered
                                  ? `Ajuste os filtros acima ou troque de ${scopeLabel} para ver outros gastos.`
                                  : period !== null
                                    ? 'Nenhuma compra feita entre essas datas. Ajuste o período ou volte ao mês.'
                                    : 'A análise por categoria começa depois da primeira importação de fatura.'
                        }
                    />
                )}

                {monthHasSpending && uncategorizedCount > 0 && (
                    <Alert>
                        <AlertTitle>
                            {uncategorizedCount === 1
                                ? '1 gasto sem categoria'
                                : `${uncategorizedCount} gastos sem categoria`}{' '}
                            ({formatBRL(uncategorizedTotalCents)})
                        </AlertTitle>
                        <AlertDescription>
                            <p>
                                Esse valor está contado nos gráficos abaixo, mas
                                ainda sem categoria própria. Classifique
                                manualmente na lista abaixo ou deixe a IA
                                sugerir uma categoria para cada um.
                            </p>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={categorizeAutomatically}
                            >
                                Categorizar automaticamente
                            </Button>
                        </AlertDescription>
                    </Alert>
                )}

                {/*
                    A série de 12 meses independe do mês selecionado ter
                    gastos: é o único contexto que continua verdadeiro num mês
                    vazio, então fica fora do ramo do estado vazio.
                */}
                <div
                    className={
                        monthHasSpending ? 'grid gap-4 lg:grid-cols-2' : ''
                    }
                >
                    {monthHasSpending && (
                        <Card>
                            <CardHeader>
                                <CardTitle>Gastos por categoria</CardTitle>
                                {isFiltered && (
                                    <CardDescription>
                                        Subtotal das categorias selecionadas:{' '}
                                        {formatBRL(filteredTotalCents)}. Não é o
                                        total do {scopeLabel}.
                                    </CardDescription>
                                )}
                            </CardHeader>
                            <CardContent>
                                {breakdown.categories.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        Nenhum gasto categorizado neste{' '}
                                        {scopeLabel} ainda.
                                    </p>
                                ) : (
                                    <CategoryBreakdownChart
                                        categories={breakdown.categories}
                                    />
                                )}
                            </CardContent>
                        </Card>
                    )}

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {period === null
                                    ? 'Últimos 12 meses'
                                    : 'Meses do período'}
                            </CardTitle>
                            {period !== null && (
                                <CardDescription>
                                    Pela data da compra; parceladas entram com o
                                    valor total no mês em que foram compradas.
                                </CardDescription>
                            )}
                            {isFiltered && (
                                <CardDescription>
                                    Evolução apenas das categorias selecionadas
                                    — não é o total do {scopeLabel}.
                                </CardDescription>
                            )}
                        </CardHeader>
                        <CardContent>
                            <CategoryTrendChart
                                months={breakdown.months}
                                categories={trendCategories}
                                uncategorizedColor={uncategorizedColor}
                                includeUncategorized={
                                    includeUncategorizedInTrend
                                }
                            />
                        </CardContent>
                    </Card>
                </div>

                {entries.length > 0 && (
                    <Card>
                        <CardContent className="overflow-x-auto p-0">
                            <table className="w-full text-sm">
                                <thead className="border-b text-left">
                                    <tr>
                                        <SortableHeader
                                            column="descricao"
                                            label="Descrição"
                                            active={sort}
                                            direction={direction}
                                            href={sortHref}
                                        />
                                        <SortableHeader
                                            column="cartao"
                                            label="Cartão"
                                            active={sort}
                                            direction={direction}
                                            href={sortHref}
                                        />
                                        <SortableHeader
                                            column="data"
                                            label="Data"
                                            active={sort}
                                            direction={direction}
                                            href={sortHref}
                                        />
                                        <SortableHeader
                                            column="valor"
                                            label="Valor"
                                            active={sort}
                                            direction={direction}
                                            href={sortHref}
                                        />
                                        <SortableHeader
                                            column="categoria"
                                            label="Categoria"
                                            active={sort}
                                            direction={direction}
                                            href={sortHref}
                                        />
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {entries.map((entry) => (
                                        <tr
                                            key={`${entry.kind}-${entry.id}-${entry.installment_label ?? 'unico'}`}
                                        >
                                            <td className="p-3">
                                                <p className="font-medium">
                                                    {entry.description}
                                                </p>
                                                {entry.installment_label && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {period === null
                                                            ? `Parcela ${entry.installment_label}`
                                                            : `Parcelada em ${entry.installment_label} (valor total)`}
                                                    </p>
                                                )}
                                            </td>
                                            <td className="p-3">
                                                {entry.card_name}
                                            </td>
                                            <td className="p-3 tabular-nums">
                                                {formatDate(entry.purchased_at)}
                                            </td>
                                            <td className="p-3 tabular-nums">
                                                {formatBRL(entry.amount_cents)}
                                            </td>
                                            <td className="p-3">
                                                <Select
                                                    value={
                                                        entry.category ??
                                                        NO_CATEGORY
                                                    }
                                                    onValueChange={(value) =>
                                                        changeCategory(
                                                            entry,
                                                            value,
                                                        )
                                                    }
                                                >
                                                    <SelectTrigger
                                                        size="sm"
                                                        className="w-44"
                                                    >
                                                        <SelectValue />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem
                                                            value={NO_CATEGORY}
                                                        >
                                                            Sem categoria
                                                        </SelectItem>
                                                        {categories.map(
                                                            (category) => (
                                                                <SelectItem
                                                                    key={
                                                                        category.value
                                                                    }
                                                                    value={
                                                                        category.value
                                                                    }
                                                                >
                                                                    <span
                                                                        aria-hidden="true"
                                                                        className="size-2.5 shrink-0 rounded-full"
                                                                        style={{
                                                                            backgroundColor:
                                                                                category.color,
                                                                        }}
                                                                    />
                                                                    {
                                                                        category.label
                                                                    }
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </CardContent>
                    </Card>
                )}
            </div>
        </>
    );
}

Spending.layout = {
    breadcrumbs: [{ title: 'Gastos', href: spending.index() }],
};
