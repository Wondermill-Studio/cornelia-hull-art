const clock = new Intl.DateTimeFormat('en-GB', {
    hour: 'numeric',
    minute: '2-digit',
    hour12: true,
});

const fullDate = new Intl.DateTimeFormat('en-GB', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
});

function startOfDay(date: Date): number {
    return new Date(
        date.getFullYear(),
        date.getMonth(),
        date.getDate(),
    ).getTime();
}

/**
 * A moment in her own words, in the time of the laptop she is using:
 * "Today at 3:42 pm", "Yesterday at 9:05 am", then "28 November 2026 at
 * 4:10 pm".
 */
export function friendlyDate(
    value: string | Date,
    now: Date = new Date(),
): string {
    const date = typeof value === 'string' ? new Date(value) : value;
    const time = clock.format(date);
    const days = Math.round((startOfDay(now) - startOfDay(date)) / 86_400_000);

    if (days === 0) {
        return `Today at ${time}`;
    }

    if (days === 1) {
        return `Yesterday at ${time}`;
    }

    return `${fullDate.format(date)} at ${time}`;
}
