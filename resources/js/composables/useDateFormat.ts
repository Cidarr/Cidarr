import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

export type UiSettingsProps = {
    shortDateFormat: string;
    longDateFormat: string;
    timeFormat: string;
    showRelativeDates: boolean;
};

const defaultSettings: UiSettingsProps = {
    shortDateFormat: 'MMM D YYYY',
    longDateFormat: 'dddd, MMMM D YYYY',
    timeFormat: 'h(:mm)a',
    showRelativeDates: true,
};

const shortMonths = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
];

const longMonths = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
];

const weekdays = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
];

function pad(value: number): string {
    return String(value).padStart(2, '0');
}

function parseDate(iso: string | null | undefined): Date | null {
    if (!iso) {
        return null;
    }

    const parsed = new Date(iso);

    return Number.isNaN(parsed.getTime()) ? null : parsed;
}

function startOfLocalDay(date: Date): number {
    return new Date(
        date.getFullYear(),
        date.getMonth(),
        date.getDate(),
    ).getTime();
}

function calendarDayDiff(date: Date, reference: Date): number {
    return Math.round(
        (startOfLocalDay(reference) - startOfLocalDay(date)) / 86_400_000,
    );
}

export function useDateFormat() {
    const page = usePage<{ uiSettings?: UiSettingsProps }>();
    const settings = computed<UiSettingsProps>(
        () => page.props.uiSettings ?? defaultSettings,
    );

    function formatShortDate(iso: string | null | undefined): string {
        const date = parseDate(iso);

        if (!date) {
            return '—';
        }

        const year = date.getFullYear();
        const monthIndex = date.getMonth();
        const month = monthIndex + 1;
        const day = date.getDate();

        switch (settings.value.shortDateFormat) {
            case 'DD MMM YYYY':
                return `${pad(day)} ${shortMonths[monthIndex]} ${year}`;
            case 'MM/D/YYYY':
                return `${pad(month)}/${day}/${year}`;
            case 'MM/DD/YYYY':
                return `${pad(month)}/${pad(day)}/${year}`;
            case 'DD/MM/YYYY':
                return `${pad(day)}/${pad(month)}/${year}`;
            case 'YYYY-MM-DD':
                return `${year}-${pad(month)}-${pad(day)}`;
            case 'MMM D YYYY':
            default:
                return `${shortMonths[monthIndex]} ${day} ${year}`;
        }
    }

    function formatLongDate(iso: string | null | undefined): string {
        const date = parseDate(iso);

        if (!date) {
            return '';
        }

        const weekday = weekdays[date.getDay()];
        const month = longMonths[date.getMonth()];
        const day = date.getDate();
        const year = date.getFullYear();

        if (settings.value.longDateFormat === 'dddd, D MMMM YYYY') {
            return `${weekday}, ${day} ${month} ${year}`;
        }

        return `${weekday}, ${month} ${day} ${year}`;
    }

    function formatTime(iso: string | null | undefined): string {
        const date = parseDate(iso);

        if (!date) {
            return '';
        }

        return formatClock(date.getHours(), date.getMinutes());
    }

    function formatTimeOfDay(time: string): string {
        const [hours, minutes] = time.split(':').map(Number);

        return formatClock(hours, minutes);
    }

    function formatClock(hours: number, minutes: number): string {
        if (settings.value.timeFormat === 'HH:mm') {
            return `${pad(hours)}:${pad(minutes)}`;
        }

        const period = hours >= 12 ? 'pm' : 'am';
        const hour12 = hours % 12 || 12;

        return minutes === 0
            ? `${hour12}${period}`
            : `${hour12}:${pad(minutes)}${period}`;
    }

    function formatDateTime(iso: string | null | undefined): string {
        const longDate = formatLongDate(iso);

        if (!longDate) {
            return '';
        }

        return `${longDate} ${formatTime(iso)}`;
    }

    function formatDateCell(
        iso: string | null | undefined,
        nowMs = Date.now(),
    ): string {
        const date = parseDate(iso);

        if (!date) {
            return '—';
        }

        if (!settings.value.showRelativeDates) {
            return `${formatShortDate(iso)} ${formatTime(iso)}`;
        }

        const now = new Date(nowMs);
        const dayDiff = calendarDayDiff(date, now);

        if (date.getTime() > nowMs) {
            if (dayDiff === 0) {
                return 'Today';
            }

            if (dayDiff === -1) {
                return 'Tomorrow';
            }

            return formatShortDate(iso);
        }

        const diffSeconds = Math.floor((nowMs - date.getTime()) / 1000);

        if (diffSeconds < 60) {
            return 'just now';
        }

        const diffMinutes = Math.floor(diffSeconds / 60);

        if (diffMinutes < 60) {
            return `${diffMinutes}m ago`;
        }

        const diffHours = Math.floor(diffMinutes / 60);

        if (dayDiff === 0) {
            return diffHours < 6 ? `${diffHours}h ago` : 'Today';
        }

        if (dayDiff === 1) {
            return 'Yesterday';
        }

        if (dayDiff <= 7) {
            return `${dayDiff}d ago`;
        }

        return formatShortDate(iso);
    }

    function formatFutureDateCell(
        iso: string | null | undefined,
        nowMs = Date.now(),
    ): string {
        const date = parseDate(iso);

        if (!date) {
            return '—';
        }

        if (!settings.value.showRelativeDates) {
            return `${formatShortDate(iso)} ${formatTime(iso)}`;
        }

        const diffSeconds = Math.floor((date.getTime() - nowMs) / 1000);

        if (diffSeconds <= 60) {
            return 'now';
        }

        const diffMinutes = Math.round(diffSeconds / 60);

        if (diffMinutes < 60) {
            return `in ${diffMinutes}m`;
        }

        const diffHours = Math.round(diffMinutes / 60);

        if (diffHours < 24) {
            return `in ${diffHours}h`;
        }

        const dayDiff = calendarDayDiff(new Date(nowMs), date);

        if (dayDiff === 1) {
            return 'Tomorrow';
        }

        const diffDays = Math.round(diffHours / 24);

        if (diffDays <= 7) {
            return `in ${diffDays}d`;
        }

        return formatShortDate(iso);
    }

    return {
        formatShortDate,
        formatLongDate,
        formatTime,
        formatTimeOfDay,
        formatDateTime,
        formatDateCell,
        formatFutureDateCell,
    };
}
