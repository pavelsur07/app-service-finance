import { CardWidget } from '@/react/modules/balance/features/card/CardWidget';
import type { CardPageProps } from '@/react/modules/balance/features/card/card.types';
import { mountIsland } from '@/react/shared/lib/mountIsland';

/** Остров `balance-card` на карточке счёта и статьи (templates/balance/card.html.twig). Только монтирование. */
mountIsland<CardPageProps>('balance-card', 'Карточка', (props) => (
    <CardWidget {...props} />
));
