import { currencySymbol, formatDecimal } from '@/react/shared/format/amount';

/** Сумма текстом со знаком валюты, как Twig `vf_money`. */
export const money = (value: string, currency: string): string => `${formatDecimal(value, 2)}\xa0${currencySymbol(currency)}`;
