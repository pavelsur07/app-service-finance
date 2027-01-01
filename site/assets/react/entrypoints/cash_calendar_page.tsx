import { CalendarWidget } from '@/react/modules/cash/features/payment-calendar/CalendarWidget';
import type { CalendarProps } from '@/react/modules/cash/features/payment-calendar/calendar';
import { mountIsland } from '@/react/shared/lib/mountIsland';

mountIsland<CalendarProps>('cash-calendar', 'Платёжный календарь', (props) => (
    <CalendarWidget {...props} />
));
