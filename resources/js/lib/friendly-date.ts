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
 * "Today at 3:42 pm", "Yesterday at 9:05 am", "Tomorrow at 1:08 pm" (when a
 * link stops working), then "28 November 2026 at 4:10 pm".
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

    if (days === -1) {
        return `Tomorrow at ${time}`;
    }

    return `${fullDate.format(date)} at ${time}`;
}

/** The same in the middle of a sentence: "today at 3:42 pm". */
export function friendlyDateInSentence(
    value: string | Date,
    now: Date = new Date(),
): string {
    const words = friendlyDate(value, now);

    return /^(Today|Yesterday|Tomorrow) /.test(words)
        ? words.charAt(0).toLowerCase() + words.slice(1)
        : words;
}
