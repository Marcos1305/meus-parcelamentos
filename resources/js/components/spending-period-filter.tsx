import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { SpendingPeriod } from '@/types';

type SpendingPeriodFilterProps = {
    /** Periodo inicial dos campos: o ativo, ou os limites do mes em tela. */
    defaultPeriod: SpendingPeriod;
    isActive: boolean;
    hrefFor: (period: SpendingPeriod) => string;
    clearHref: string;
};

/**
 * Os campos sao a fonte do periodo so ate o envio: depois a url manda, como
 * nos demais filtros da tela. Um periodo invalido volta do servidor como erro
 * de validacao, com a tela de volta ao mes.
 */
export function SpendingPeriodFilter({
    defaultPeriod,
    isActive,
    hrefFor,
    clearHref,
}: SpendingPeriodFilterProps) {
    const { errors } = usePage().props;
    const [from, setFrom] = useState(defaultPeriod.from);
    const [until, setUntil] = useState(defaultPeriod.until);

    function apply(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        router.get(hrefFor({ from, until }), {}, { preserveState: true });
    }

    return (
        <form
            onSubmit={apply}
            className="grid gap-1.5"
            aria-label="Filtrar por período"
        >
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-1.5">
                    <Label htmlFor="periodo-de">De</Label>
                    <Input
                        id="periodo-de"
                        type="date"
                        value={from}
                        max={until}
                        onChange={(event) => setFrom(event.target.value)}
                        required
                        className="w-40"
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="periodo-ate">Até</Label>
                    <Input
                        id="periodo-ate"
                        type="date"
                        value={until}
                        min={from}
                        onChange={(event) => setUntil(event.target.value)}
                        required
                        className="w-40"
                    />
                </div>
                <Button type="submit" variant="outline">
                    Filtrar período
                </Button>
                {isActive && (
                    <Button variant="ghost" asChild>
                        <Link href={clearHref}>Voltar ao mês</Link>
                    </Button>
                )}
            </div>
            <InputError message={errors.de} />
            <InputError message={errors.ate} />
        </form>
    );
}
