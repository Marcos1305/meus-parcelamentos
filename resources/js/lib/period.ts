import type { SpendingPeriod } from '@/types';

export function monthBounds(month: string): SpendingPeriod {
    const [year, monthNumber] = month.split('-').map(Number);
    const lastDay = new Date(Date.UTC(year, monthNumber, 0)).getUTCDate();

    return {
        from: `${month}-01`,
        until: `${month}-${String(lastDay).padStart(2, '0')}`,
    };
}
