import { TYPE_ICONS as ICONS } from '@/components/requests/type-icons';
import { CheckOption, RadioOption, RadioStack } from '@/components/ui/radio-group';
import { type OptionList, type RequestTypeOption } from '@/types/requests';
import { CircleAlert, type LucideIcon, ShoppingCart } from 'lucide-react';
import { type ReactNode, useState } from 'react';

// V2-2: the request type as the first block of the form. RADIO-1: the shared
// radio rows (RadioOption) with an icon square; native radios in fieldsets
// (arrow keys move between them).
// Kyle, 2026-12-07: two steps. The main choice is four cards (Ad Hoc,
// Variation of Tender, Excess Tender, Special Purchase); a group of types
// ("Ad Hoc") is one card, and choosing it opens its types underneath
// (Emergency, Tender Unable to Supply, Not Awarded). The caller's follow-up
// (Variation Requested) opens underneath the same way. The options, their
// order and their group come from the server (type_options); no type code is
// known or checked here.
// Kyle, 2026-12-16: under a group card the choices are two lines, as the server's `pick` says. Line 1 is
// checkboxes (Emergency, Tender Unable to Supply): either or both. Line 2 is one set of radios: Not Awarded,
// then the variation kinds (Price Variation, Other Variation). It is one line OR the other: a tick clears the
// radio and a radio clears the ticks. The server sends a type for both ticks, with the reasons it `combines`;
// the variation kind is saved beside the type. Every change goes through the page's changeType, an Inertia request
// in the background (no page reload).

interface TypeCardsProps {
    /** The draft's current type code. */
    value: string;
    options: RequestTypeOption[];
    /**
     * A type code, or '' to clear the type (a group card chosen before one of its types). `kind` is the
     * variation kind saved with it ('' for none); left out, the saved kind stays as it is.
     */
    onChange: (code: string, kind?: string) => void;
    disabled: boolean;
    error?: string;
    /** Shown after a change that hid a section. */
    showHiddenNote: boolean;
    /** Kyle, 2026-12-07: a follow-up question for the chosen type (Variation Requested), shown under the cards. */
    followUp?: ReactNode;
    /** Kyle, 2026-12-16: the variation kinds offered beside Not Awarded, the draft's current one, and the radios' id and error. */
    variation: { id: string; options: OptionList; value: string; error?: ReactNode; describedBy?: string };
}

const ID = 'request-type';

/** One card of the main choice: a type, or a group of types. */
interface MainChoice {
    key: string;
    label: string;
    Icon?: LucideIcon;
    /** The group's types; empty for a single type. */
    members: RequestTypeOption[];
}

/** The group's card icon (display only). */
const GROUP_ICON: LucideIcon = ShoppingCart;

/** "Ad Hoc - Emergency" reads "Emergency" under the Ad Hoc card. */
function memberLabel(option: RequestTypeOption): string {
    const prefix = `${option.group} - `;

    return option.label.startsWith(prefix) ? option.label.slice(prefix.length) : option.label;
}

/** onShade: on a shaded row (Emergency, Tender Unable to Supply) the square is white so it still stands out. */
function iconSquare(Icon: LucideIcon | undefined, size: 'md' | 'sm', onShade = false) {
    if (!Icon) {
        return undefined;
    }

    return (
        <span
            className={
                size === 'md'
                    ? 'bg-accent text-accent-content rounded-selector flex size-8 shrink-0 items-center justify-center'
                    : onShade
                      ? 'bg-base-100 text-accent-content rounded-selector flex size-6 shrink-0 items-center justify-center'
                      : 'bg-accent text-accent-content rounded-selector flex size-6 shrink-0 items-center justify-center'
            }
            aria-hidden="true"
        >
            <Icon className={size === 'md' ? 'size-4' : 'size-3.5'} />
        </span>
    );
}

/** The type for exactly these reasons: the one reason's own, else the combined type; undefined when there is none. */
function typeFor(options: RequestTypeOption[], reasons: string[]): string | undefined {
    if (reasons.length === 1) {
        return reasons[0];
    }

    return options.find((option) => option.combines.length === reasons.length && option.combines.every((code) => reasons.includes(code)))?.code;
}

export function TypeCards({ value, options, onChange, disabled, error, showHiddenNote, followUp, variation }: TypeCardsProps) {
    const choices: MainChoice[] = [];
    for (const option of options) {
        if (option.combines.length > 0 || option.pick === 'variation') {
            continue; // shown as its reasons or its variation kind chosen, never as a card
        }
        if (option.group === null) {
            choices.push({ key: option.code, label: option.label, Icon: option.icon ? ICONS[option.icon] : undefined, members: [] });
            continue;
        }
        const key = `group-${option.group}`;
        const group = choices.find((choice) => choice.key === key);
        if (group) {
            group.members.push(option);
        } else {
            choices.push({ key, label: option.group, Icon: GROUP_ICON, members: [option] });
        }
    }

    // A group card chosen before one of its types (nothing is saved until a type is chosen).
    const [openGroup, setOpenGroup] = useState<string | null>(null);
    const current = options.find((option) => option.code === value);
    const savedKey = current ? (current.group === null ? current.code : `group-${current.group}`) : null;
    const selectedKey = openGroup ?? savedKey;
    const selected = choices.find((choice) => choice.key === selectedKey);

    // The two lines under a group card, read from the saved type and its variation kind.
    const checks = selected?.members.filter((option) => option.pick === 'check') ?? [];
    const radios = selected?.members.filter((option) => option.pick !== 'check') ?? [];
    const variationType = options.find((option) => option.pick === 'variation' && option.group === selected?.label)?.code;
    const reasons = openGroup !== null || current === undefined ? [] : current.combines.length > 0 ? current.combines : [current.code];
    const savedTicks = checks.map((option) => option.code).filter((code) => reasons.includes(code));
    const reasonRadio = radios.find((option) => reasons.includes(option.code))?.code;
    // Not Awarded and a variation kind are one choice: a kind left on a Not Awarded draft does not count.
    const savedSecond = reasonRadio ?? (openGroup === null && current?.group === selected?.label ? variation.value : '');
    // A draft saved while a tick could go with the second line: nothing shows as chosen until one is chosen again.
    const mixed = savedTicks.length > 0 && savedSecond !== '';
    const ticked = mixed ? [] : savedTicks;
    const second = mixed ? '' : savedSecond;

    // A draft whose type is not one of the options has not chosen one yet.
    const unselected = current === undefined;
    const describedBy =
        [unselected ? `${ID}-choose` : null, error ? `${ID}-error` : null, showHiddenNote ? `${ID}-note` : null].filter(Boolean).join(' ') ||
        undefined;

    const chooseMain = (key: string) => {
        const choice = choices.find((c) => c.key === key);
        if (!choice) {
            return;
        }
        if (choice.members.length > 0) {
            // Keep a type already chosen in this group. Otherwise the saved type is cleared (an empty
            // code) so the form leaves the other type's steps, and waits for one of the group's types.
            if (savedKey === key) {
                setOpenGroup(null);

                return;
            }
            setOpenGroup(key);
            if (current !== undefined || variation.value !== '') {
                onChange('', '');
            }

            return;
        }
        setOpenGroup(null);
        onChange(choice.key);
    };

    // Kyle, 2026-12-16: the ticks alone give the type, and no variation kind. With nothing ticked the group
    // stays open and the type is cleared, as a group card chosen before a reason.
    const toggle = (code: string, checked: boolean) => {
        const ticks = checks.map((option) => option.code).filter((c) => (c === code ? checked : ticked.includes(c)));
        const type = (ticks.length > 0 ? typeFor(options, ticks) : undefined) ?? '';
        setOpenGroup(type === '' ? selectedKey : null);
        onChange(type, '');
    };

    // Not Awarded is its own type; a variation kind is saved beside the variation type. Either clears the ticks.
    const chooseRadio = (type: string, kind: string) => {
        setOpenGroup(null);
        onChange(type, kind);
    };

    // The follow-up belongs to the saved type: hidden while a group card waits for its type.
    const showFollowUp = followUp && openGroup === null && selected;

    // V2-5: inside section 1 "Request Type" (the numbered panel is the card); the legend repeats the title for screen readers.
    return (
        <fieldset id={ID} className="space-y-3" aria-describedby={describedBy} disabled={disabled}>
            <legend className="sr-only">Request Type</legend>

            {unselected && openGroup === null && (
                <p id={`${ID}-choose`} className="text-base-content/70 text-sm">
                    Choose a request type to continue.
                </p>
            )}

            <RadioStack className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4">
                {choices.map((choice) => (
                    <RadioOption
                        key={choice.key}
                        id={`${ID}-main-${choice.key}`}
                        name={`${ID}-main`}
                        value={choice.key}
                        checked={selectedKey === choice.key}
                        onChange={chooseMain}
                        label={<span className="capitalize">{choice.label}</span>}
                        // V2-4b item 7: a type must be chosen before the form goes on (RequestSections::REQUEST_TYPE_NEEDED).
                        // No form element is submitted here, so this only tells assistive technology; validation is the server's.
                        required
                        icon={iconSquare(choice.Icon, 'md')}
                    />
                ))}
            </RadioStack>

            {selected && selected.members.length > 0 && (
                <fieldset className="fieldset border-primary/30 min-w-0 gap-3 border-l-2 py-0 pl-4">
                    <legend className="fieldset-legend pt-0 text-sm capitalize">{selected.label} Reason</legend>
                    <p id={`${ID}-combine`} className="text-base-content/70 text-sm">
                        Tick one or both reasons, or choose one of the options under them instead.
                    </p>
                    {mixed && (
                        <p role="status" className="alert alert-warning alert-soft text-sm">
                            <CircleAlert aria-hidden="true" className="size-4 shrink-0" />
                            <span>This draft has two choices that no longer go together. Choose again.</span>
                        </p>
                    )}
                    {checks.length > 0 && (
                        <RadioStack className="grid grid-cols-1 sm:grid-cols-2">
                            {checks.map((option) => (
                                <CheckOption
                                    key={option.code}
                                    id={`${ID}-${option.code}`}
                                    value={option.code}
                                    checked={ticked.includes(option.code)}
                                    onChange={toggle}
                                    describedBy={`${ID}-combine`}
                                    label={<span className="capitalize">{memberLabel(option)}</span>}
                                    icon={iconSquare(option.icon ? ICONS[option.icon] : undefined, 'sm', true)}
                                />
                            ))}
                        </RadioStack>
                    )}
                    {checks.length > 0 && <div className="divider my-0 text-sm">Or</div>}
                    <fieldset id={variation.id} className="grid min-w-0 gap-2 outline-none" aria-describedby={variation.describedBy} tabIndex={-1}>
                        <legend className="sr-only">Not Awarded or Variation</legend>
                        <RadioStack className="grid grid-cols-1 sm:grid-cols-3">
                            {radios.map((option) => (
                                <RadioOption
                                    key={option.code}
                                    id={`${ID}-${option.code}`}
                                    name={ID}
                                    value={option.code}
                                    checked={second === option.code}
                                    onChange={(code) => chooseRadio(code, '')}
                                    label={<span className="capitalize">{memberLabel(option)}</span>}
                                />
                            ))}
                            {variation.options.map((option) => (
                                <RadioOption
                                    key={option.value}
                                    id={`${ID}-${option.value}`}
                                    name={ID}
                                    value={option.value}
                                    checked={second === option.value}
                                    onChange={(kind) => chooseRadio(variationType ?? '', kind)}
                                    label={<span className="capitalize">{option.label}</span>}
                                />
                            ))}
                        </RadioStack>
                        {variation.error}
                    </fieldset>
                </fieldset>
            )}

            {showFollowUp && <div className="border-primary/30 max-w-3xl min-w-0 border-l-2 pl-4">{followUp}</div>}

            {error && (
                <p id={`${ID}-error`} role="alert" className="text-error flex items-start gap-1.5 text-sm">
                    <CircleAlert aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
                    <span className="min-w-0 break-words">{error}</span>
                </p>
            )}
            {showHiddenNote && (
                <p id={`${ID}-note`} role="status" className="text-base-content/70 text-sm">
                    Changing the type may hide sections. What you entered there is kept until you submit.
                </p>
            )}
        </fieldset>
    );
}
