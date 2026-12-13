import { AnimatePresence, LazyMotion, useReducedMotion } from 'motion/react';
import { div as MotionDiv } from 'motion/react-m';
import { useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import { FilterPills } from '@/components/site/filter-pills';
import { TokenReadout } from '@/components/styleguide/token-readout';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import {
    buildVariants,
    defaultPreset,
    loadMotionFeatures,
    perspectiveTemplate,
    presetNames,
    resolveTransition,
    useMotionReady,
    useMotionTokens,
} from '@/motion';
import type {
    CubicBezier,
    Direction,
    MotionHalf,
    MotionPreset,
    MotionTokens,
    PresetName,
} from '@/motion';

/*
 * The motion reference of /styleguide (docs/motion.md): the tokens as the
 * active theme sets them, every named preset, and a playground to try
 * other values. Nothing here is stored; a developer copies what they like
 * into a page's `publicPage({ transition })`.
 */

const tokenNames = [
    'duration-fast',
    'duration-base',
    'duration-slow',
    'duration-slower',
    'stagger',
    'ease-standard',
    'ease-enter',
    'ease-exit',
    'distance-sm',
    'distance-md',
    'distance-lg',
    'distance-xl',
    'scale-subtle',
    'scale-reveal',
    'rotate-turn',
    'perspective',
    'spring-stiffness',
    'spring-damping',
];

const presetNotes: Record<PresetName, string> = {
    fade: 'Fades out, then in.',
    'fade-rise':
        'The default for a page: fades out, then fades in with a slight rise.',
    rise: 'The gallery and the home page: rises from below as it fades in, sinks as it leaves.',
    'turn-left':
        'Her biography: turns into view from the left, like a pane of a View-Master.',
    'turn-right':
        'The same from the right. For the commission request, when that page exists.',
    reveal: 'A piece: the picture grows a little into place, the words follow.',
    none: 'No transition.',
};

function SamplePage({ title }: { title: string }) {
    return (
        <div className="flex h-full flex-col gap-3 rounded-panel bg-card p-5 text-card-foreground">
            <p className="font-heading text-h4">{title}</p>
            <div className="flex flex-1 gap-3">
                <span className="w-2/5 rounded-tile bg-muted" />
                <span className="flex flex-1 flex-col gap-2 pt-1">
                    <span className="h-2 w-4/5 rounded-full bg-muted" />
                    <span className="h-2 w-3/5 rounded-full bg-muted" />
                    <span className="h-2 w-2/3 rounded-full bg-muted" />
                </span>
            </div>
        </div>
    );
}

type StageProps = {
    halves: MotionPreset;
    tokens: MotionTokens;
    /** Changes to play the transition: the sample leaves, another arrives. */
    turn: number;
    label: string;
};

/**
 * A small page that leaves and arrives with the given halves. (Here the
 * next waits for the last to go; on the site the two share the screen, see
 * PageTransition.)
 */
function Stage({ halves, tokens, turn, label }: StageProps) {
    // As PageTransition: nothing moves until the animation code is here.
    const ready = useMotionReady();
    const reduced = (useReducedMotion() ?? false) || !ready;
    const variants = useMemo(
        () => buildVariants(halves, tokens, { reduced }),
        [halves, tokens, reduced],
    );

    return (
        <div
            data-motion-stage={label}
            className="h-44 overflow-hidden rounded-panel bg-muted/50 p-4"
        >
            <AnimatePresence mode="wait" initial={false}>
                <MotionDiv
                    key={turn}
                    data-motion-sample={turn}
                    className="h-full"
                    variants={variants}
                    initial="initial"
                    animate="enter"
                    exit="exit"
                    transformTemplate={perspectiveTemplate(
                        halves.enter,
                        tokens,
                    )}
                >
                    <SamplePage title={turn % 2 === 0 ? 'Gallery' : 'About'} />
                </MotionDiv>
            </AnimatePresence>
        </div>
    );
}

function PresetCard({
    name,
    tokens,
}: {
    name: PresetName;
    tokens: MotionTokens;
}) {
    const [turn, setTurn] = useState(0);
    const halves = useMemo(() => resolveTransition({ preset: name }), [name]);

    return (
        <li className="flex flex-col gap-3">
            <Stage halves={halves} tokens={tokens} turn={turn} label={name} />
            <div className="flex items-start justify-between gap-4">
                <div className="flex flex-col gap-1">
                    <code className="font-mono text-small font-semibold">
                        {name}
                        {name === defaultPreset && ' (default)'}
                    </code>
                    <p className="text-small text-muted-foreground">
                        {presetNotes[name]}
                    </p>
                </div>
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setTurn((current) => current + 1)}
                >
                    Play<span className="sr-only"> {name}</span>
                </Button>
            </div>
        </li>
    );
}

/** One half with every value as a number, as the playground's controls. */
type Controls = {
    duration: number;
    easing: 'standard' | 'enter' | 'exit' | 'custom';
    bezier: [number, number, number, number];
    delay: number;
    direction: Direction;
    distance: number;
    opacity: number;
    scale: number;
    rotate: number;
    axis: 'x' | 'y' | 'z';
    perspective: number;
    originX: number;
    originY: number;
    spring: boolean;
    stiffness: number;
    damping: number;
};

function toControls(half: MotionHalf, tokens: MotionTokens): Controls {
    const named = typeof half.easing === 'string' ? half.easing : undefined;
    const bezier: CubicBezier =
        typeof half.easing === 'object'
            ? half.easing
            : tokens.ease[named ?? 'standard'];
    const spring = typeof half.spring === 'object' ? half.spring : {};

    return {
        duration:
            typeof half.duration === 'number'
                ? half.duration
                : tokens.duration[half.duration ?? 'base'],
        easing: named ?? 'custom',
        bezier: [...bezier],
        delay: half.delay ?? 0,
        direction: half.direction ?? 'up',
        distance:
            typeof half.distance === 'number'
                ? half.distance
                : half.distance
                  ? tokens.distance[half.distance]
                  : 0,
        opacity: half.opacity ?? 0,
        scale:
            typeof half.scale === 'number'
                ? half.scale
                : half.scale
                  ? tokens.scale[half.scale]
                  : 1,
        rotate:
            half.rotate === 'turn'
                ? tokens.turn
                : half.rotate === '-turn'
                  ? -tokens.turn
                  : (half.rotate ?? 0),
        axis: half.axis ?? 'y',
        perspective: half.perspective ?? tokens.perspective,
        originX: half.origin?.x ?? 0.5,
        originY: half.origin?.y ?? 0.5,
        spring: Boolean(half.spring),
        stiffness: spring.stiffness ?? tokens.spring.stiffness,
        damping: spring.damping ?? tokens.spring.damping,
    };
}

function toHalf(controls: Controls): MotionHalf {
    return {
        duration: controls.duration,
        easing:
            controls.easing === 'custom' ? controls.bezier : controls.easing,
        delay: controls.delay,
        direction: controls.direction,
        distance: controls.distance,
        opacity: controls.opacity,
        scale: controls.scale,
        rotate: controls.rotate,
        axis: controls.axis,
        perspective: controls.perspective,
        origin: { x: controls.originX, y: controls.originY },
        spring: controls.spring
            ? { stiffness: controls.stiffness, damping: controls.damping }
            : false,
    };
}

/** The overrides to write in a page: only what differs from the preset. */
function overrides(controls: Controls, preset: Controls): MotionHalf {
    const half = toHalf(controls);
    const before = toHalf(preset);
    const changed: Record<string, unknown> = {};

    for (const key of Object.keys(half) as (keyof MotionHalf)[]) {
        if (JSON.stringify(half[key]) !== JSON.stringify(before[key])) {
            changed[key] = half[key];
        }
    }

    return changed;
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <label className="flex flex-col gap-1.5 text-small font-semibold">
            {label}
            {children}
        </label>
    );
}

const control =
    'h-9 rounded-md border border-input bg-background px-2 text-small font-normal text-foreground';

type RangeProps = {
    label: string;
    value: number;
    min: number;
    max: number;
    step: number;
    unit?: string;
    onChange: (value: number) => void;
};

function Range({ label, value, min, max, step, unit, onChange }: RangeProps) {
    return (
        <Field label={`${label}: ${value}${unit ?? ''}`}>
            <input
                type="range"
                className="accent-primary"
                min={min}
                max={max}
                step={step}
                value={value}
                onChange={(event) => onChange(Number(event.target.value))}
            />
        </Field>
    );
}

type ChoiceProps<Value extends string> = {
    label: string;
    value: Value;
    options: readonly Value[];
    onChange: (value: Value) => void;
};

function Choice<Value extends string>({
    label,
    value,
    options,
    onChange,
}: ChoiceProps<Value>) {
    return (
        <Field label={label}>
            <select
                className={control}
                value={value}
                onChange={(event) => onChange(event.target.value as Value)}
            >
                {options.map((option) => (
                    <option key={option} value={option}>
                        {option}
                    </option>
                ))}
            </select>
        </Field>
    );
}

const halfNames = ['enter', 'exit'] as const;
const bezierPlaces = ['x1', 'y1', 'x2', 'y2'] as const;

/** Try other values on a preset; nothing is saved. */
function Playground({ tokens }: { tokens: MotionTokens }) {
    const [preset, setPreset] = useState<PresetName>(defaultPreset);
    const [editing, setEditing] = useState<'enter' | 'exit'>('enter');
    const [turn, setTurn] = useState(0);
    const base = useMemo(() => {
        const halves = resolveTransition({ preset });

        return {
            enter: toControls(halves.enter, tokens),
            exit: toControls(halves.exit, tokens),
        };
    }, [preset, tokens]);
    const [changes, setChanges] = useState<{
        preset: PresetName;
        enter: Partial<Controls>;
        exit: Partial<Controls>;
    }>({ preset, enter: {}, exit: {} });
    // Another preset starts from its own values.
    const own =
        changes.preset === preset ? changes : { preset, enter: {}, exit: {} };
    const controls = {
        enter: { ...base.enter, ...own.enter },
        exit: { ...base.exit, ...own.exit },
    };
    const current = controls[editing];
    const halves = useMemo<MotionPreset>(
        () => ({
            enter: toHalf({ ...base.enter, ...own.enter }),
            exit: toHalf({ ...base.exit, ...own.exit }),
        }),
        [base, own.enter, own.exit],
    );
    const set = (change: Partial<Controls>) =>
        setChanges({
            ...own,
            [editing]: { ...own[editing], ...change },
        });
    const written = {
        preset,
        ...Object.fromEntries(
            halfNames
                .map((half) => [half, overrides(controls[half], base[half])])
                .filter(([, changed]) => Object.keys(changed).length > 0),
        ),
    };

    return (
        <div
            data-motion-playground=""
            className="grid gap-8 lg:grid-cols-2 lg:items-start"
        >
            <div className="flex flex-col gap-5">
                <div className="flex flex-col gap-2">
                    <p className="text-small font-semibold">
                        Start from a preset
                    </p>
                    <FilterPills
                        label="Preset to start from"
                        value={preset}
                        onValueChange={(value) =>
                            setPreset(value as PresetName)
                        }
                        options={presetNames.map((name) => ({
                            value: name,
                            label: name,
                        }))}
                    />
                </div>
                <FilterPills
                    label="Half to change"
                    value={editing}
                    onValueChange={(value) =>
                        setEditing(value === 'exit' ? 'exit' : 'enter')
                    }
                    options={[
                        { value: 'enter', label: 'Arriving (enter)' },
                        { value: 'exit', label: 'Leaving (exit)' },
                    ]}
                />
                <div className="grid gap-x-6 gap-y-4 sm:grid-cols-2">
                    <Range
                        label="Duration"
                        unit="s"
                        min={0}
                        max={2}
                        step={0.01}
                        value={current.duration}
                        onChange={(duration) => set({ duration })}
                    />
                    <Range
                        label="Delay"
                        unit="s"
                        min={0}
                        max={1}
                        step={0.01}
                        value={current.delay}
                        onChange={(delay) => set({ delay })}
                    />
                    <Choice
                        label="Easing"
                        value={current.easing}
                        options={['standard', 'enter', 'exit', 'custom']}
                        onChange={(easing) =>
                            set(
                                easing === 'custom'
                                    ? { easing }
                                    : {
                                          easing,
                                          bezier: [...tokens.ease[easing]],
                                      },
                            )
                        }
                    />
                    <Field label="Cubic Bézier (custom easing)">
                        <span className="grid grid-cols-4 gap-1.5">
                            {bezierPlaces.map((place, index) => (
                                <input
                                    key={place}
                                    type="number"
                                    aria-label={`Bézier ${place}`}
                                    className={cn(control, 'w-full')}
                                    step={0.05}
                                    min={index % 2 === 0 ? 0 : -1}
                                    max={index % 2 === 0 ? 1 : 2}
                                    disabled={current.easing !== 'custom'}
                                    value={current.bezier[index]}
                                    onChange={(event) => {
                                        const bezier: Controls['bezier'] = [
                                            ...current.bezier,
                                        ];
                                        bezier[index] = Number(
                                            event.target.value,
                                        );
                                        set({ bezier });
                                    }}
                                />
                            ))}
                        </span>
                    </Field>
                    <Choice
                        label="Direction of travel"
                        value={current.direction}
                        options={['up', 'down', 'left', 'right']}
                        onChange={(direction) => set({ direction })}
                    />
                    <Range
                        label="Distance"
                        unit="px"
                        min={0}
                        max={240}
                        step={1}
                        value={current.distance}
                        onChange={(distance) => set({ distance })}
                    />
                    <Range
                        label="Opacity at the far end"
                        min={0}
                        max={1}
                        step={0.05}
                        value={current.opacity}
                        onChange={(opacity) => set({ opacity })}
                    />
                    <Range
                        label="Scale at the far end"
                        min={0.5}
                        max={1.5}
                        step={0.005}
                        value={current.scale}
                        onChange={(scale) => set({ scale })}
                    />
                    <Range
                        label="Rotation"
                        unit="°"
                        min={-90}
                        max={90}
                        step={1}
                        value={current.rotate}
                        onChange={(rotate) => set({ rotate })}
                    />
                    <Choice
                        label="Rotation axis"
                        value={current.axis}
                        options={['x', 'y', 'z']}
                        onChange={(axis) => set({ axis })}
                    />
                    <Range
                        label="Perspective"
                        unit="px"
                        min={200}
                        max={3000}
                        step={50}
                        value={current.perspective}
                        onChange={(perspective) => set({ perspective })}
                    />
                    <Range
                        label="Origin, across"
                        min={0}
                        max={1}
                        step={0.05}
                        value={current.originX}
                        onChange={(originX) => set({ originX })}
                    />
                    <label className="flex items-center gap-2 text-small font-semibold sm:col-span-2">
                        <input
                            type="checkbox"
                            className="size-4 accent-primary"
                            checked={current.spring}
                            onChange={(event) =>
                                set({ spring: event.target.checked })
                            }
                        />
                        Move on a spring (duration and easing then apply to
                        opacity only)
                    </label>
                    {current.spring && (
                        <>
                            <Range
                                label="Spring stiffness"
                                min={40}
                                max={600}
                                step={10}
                                value={current.stiffness}
                                onChange={(stiffness) => set({ stiffness })}
                            />
                            <Range
                                label="Spring damping"
                                min={4}
                                max={60}
                                step={1}
                                value={current.damping}
                                onChange={(damping) => set({ damping })}
                            />
                        </>
                    )}
                </div>
            </div>

            <div className="flex flex-col gap-4 lg:sticky lg:top-8">
                <Stage
                    halves={halves}
                    tokens={tokens}
                    turn={turn}
                    label="playground"
                />
                <div className="flex flex-wrap gap-3">
                    <Button onClick={() => setTurn((value) => value + 1)}>
                        Replay
                    </Button>
                    <Button
                        variant="outline"
                        onClick={() =>
                            setChanges({ preset, enter: {}, exit: {} })
                        }
                    >
                        Back to the preset
                    </Button>
                </div>
                <div className="flex flex-col gap-2">
                    <p className="text-small text-muted-foreground">
                        What a page would write to get this (nothing is saved
                        here):
                    </p>
                    <pre
                        data-motion-output=""
                        tabIndex={0}
                        className="overflow-x-auto rounded-md bg-muted p-4 font-mono text-caption"
                    >
                        {`transition: ${JSON.stringify(written, null, 2)}`}
                    </pre>
                </div>
            </div>
        </div>
    );
}

export function MotionReference() {
    const tokens = useMotionTokens();
    const reduced = useReducedMotion() ?? false;

    return (
        <LazyMotion features={loadMotionFeatures} strict>
            <div className="flex flex-col gap-12">
                {reduced && (
                    <p
                        role="note"
                        className="rounded-md border border-border p-4 text-small"
                    >
                        This device asks for reduced motion, so nothing below
                        moves: every preset shows its last frame at once. That
                        is the site&apos;s behaviour for such visitors, and no
                        setting overrides it.
                    </p>
                )}

                <div className="flex flex-col gap-4">
                    <h3 className="text-h3">Tokens</h3>
                    <p className="max-w-2xl text-small text-muted-foreground">
                        As the active theme sets them. CSS uses them through
                        utilities such as <code>duration-base</code> and{' '}
                        <code>ease-enter</code>; the script layer reads the same
                        values.
                    </p>
                    <ul className="grid gap-x-8 gap-y-2 sm:grid-cols-2 lg:grid-cols-3">
                        {tokenNames.map((name) => (
                            <li
                                key={name}
                                className="flex items-baseline justify-between gap-4 border-b border-border py-1.5"
                            >
                                <code className="font-mono text-caption">
                                    --motion-{name}
                                </code>
                                <TokenReadout
                                    property={`--motion-${name}`}
                                    className="text-right"
                                />
                            </li>
                        ))}
                    </ul>
                </div>

                <div className="flex flex-col gap-4">
                    <h3 className="text-h3">Presets</h3>
                    <p className="max-w-2xl text-small text-muted-foreground">
                        Each sample leaves with the preset&apos;s leaving half
                        and the next arrives with its arriving half.
                    </p>
                    <ul
                        aria-label="Motion presets"
                        className="grid gap-x-8 gap-y-10 sm:grid-cols-2 lg:grid-cols-3"
                    >
                        {presetNames.map((name) => (
                            <PresetCard
                                key={name}
                                name={name}
                                tokens={tokens}
                            />
                        ))}
                    </ul>
                </div>

                <div className="flex flex-col gap-4">
                    <h3 className="text-h3">Playground</h3>
                    <p className="max-w-2xl text-small text-muted-foreground">
                        Start from a preset and change single properties of
                        either half, as a page can. For trying values out on
                        this device only.
                    </p>
                    <Playground tokens={tokens} />
                </div>
            </div>
        </LazyMotion>
    );
}
