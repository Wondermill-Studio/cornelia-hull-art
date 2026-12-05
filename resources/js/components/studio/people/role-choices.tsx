import { CircleAlert } from 'lucide-react';
import { useId } from 'react';
import { cn } from '@/lib/utils';
import type { StudioRole } from '@/types';

/** What each role may do, in her words (plan section 9, "Roles"). */
export const roleDescriptions: Record<StudioRole, string> = {
    owner: 'Everything, including looking after other owners.',
    administrator:
        'Everything except what touches an owner: artwork, pages, site settings, people and activity.',
    editor: 'Artwork and pages only.',
};

type Props = {
    /** The group's question, e.g. "What may they do?". */
    legend: string;
    name: string;
    roles: { value: StudioRole; label: string }[];
    value: StudioRole | null;
    onChange: (role: StudioRole) => void;
    error?: string;
};

/**
 * The roles someone may be given, as a real group of radio buttons, each
 * with what it allows. Only the roles the server allows are passed in.
 */
export function RoleChoices({
    legend,
    name,
    roles,
    value,
    onChange,
    error,
}: Props) {
    const errorId = useId();

    return (
        <fieldset
            className="grid gap-3"
            aria-describedby={error ? errorId : undefined}
            data-invalid={error ? true : undefined}
        >
            <legend className="mb-2 text-base font-semibold">{legend}</legend>

            {error && (
                <p
                    id={errorId}
                    className="flex items-start gap-2 text-base font-medium text-destructive-foreground"
                >
                    <CircleAlert
                        aria-hidden="true"
                        className="mt-0.5 size-5 shrink-0"
                    />
                    <span>{error}</span>
                </p>
            )}

            {roles.map((role) => (
                <label
                    key={role.value}
                    className={cn(
                        'flex cursor-pointer items-start gap-3 rounded-xl border-2 border-border bg-card p-4 text-card-foreground transition-colors',
                        'hover:border-input has-checked:border-primary has-checked:bg-accent has-focus-visible:ring-[3px] has-focus-visible:ring-ring',
                    )}
                >
                    <input
                        type="radio"
                        name={name}
                        value={role.value}
                        checked={value === role.value}
                        onChange={() => onChange(role.value)}
                        className="mt-1 size-5 shrink-0 accent-primary"
                    />
                    <span className="min-w-0">
                        <span className="block text-base font-semibold">
                            {role.label}
                        </span>
                        <span className="block text-base text-muted-foreground">
                            {roleDescriptions[role.value]}
                        </span>
                    </span>
                </label>
            ))}
        </fieldset>
    );
}
