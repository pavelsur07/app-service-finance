import { expect, it } from 'vitest';
import { financialUrl, costSourcesUrl } from './dealCard.api';

it('сохраняет дату финансовой карточки и кодирует поиск затрат', () => {
    expect(financialUrl('a', '')).toBe('/api/deals/a/financials');
    expect(financialUrl('a', '2027-01-01')).toBe('/api/deals/a/financials?asOf=2027-01-01');
    expect(costSourcesUrl('a', 'x&y', 2)).toBe('/api/deals/a/cost-sources?q=x%26y&page=2');
});
