import { TYPE_ICONS as ICONS } from '@/components/requests/type-icons';
import { CheckOption, RadioOption, RadioStack } from '@/components/ui/radio-group';
import { type RequestTypeOption } from '@/types/requests';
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
// Kyle, 2026-12-14: Emergency and Tender Unable to Supply are checkboxes, so both can apply. The server
// sends the combined type with the reasons it `combines`; it is never a card of its own. Ticking both
// saves the combined type. A reason that combines with nothing (Not Awarded) stays a radio: choosing it
// clears the ticks, and ticking a box replaces it. Every change goes through the page's changeType, an
// Inertia request in the background (no page reload).

interface TypeCardsProps {
    /** The draft's current type code. */
    value: string;
    options: RequestTypeOption[];
    /** A type code, or '' to clear the type (a group card chosen before one of its types). */
    onChange: (code: string) => void;
    disabled: boolean;
    error?: string;
    /** Shown after a change that hid a section. */
    showHiddenNote: boolean;
    /** Kyle, 2026-12-07: a follow-up question for the chosen type (Variation Requested), shown under the cards. Kyle, 2026-12-15: under the Ad Hoc reasons too. */
    followUp?: ReactNode;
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

/** "Tick both Emergency and Tender Unable to Supply if both apply. Not Awarded is chosen on its own." */
function combineHint(members: RequestTypeOption[], combinable: Set<string>): string {
    const together = members.filter((option) => combinable.has(option.code)).map(memberLabel);
    const alone = members.filter((option) => !combinable.has(option.code)).map(memberLabel);
    const both = `Tick both ${together.slice(0, -1).join(', ')} and ${together[together.length - 1]} if both apply.`;

    return alone.length > 0 ? `${both} ${alone.join(' and ')} is chosen on its own.` : both;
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

/** The combined type for exactly these ticked reasons, if there is one. */
function combinedFor(options: RequestTypeOption[], ticked: string[]): RequestTypeOption | undefined {
    return options.find((option) => option.combines.length === ticked.length && option.combines.every((code) => ticked.includes(code)));
}

export function TypeCards({ value, options, onChange, disabled, error, showHiddenNote, followUp }: TypeCardsProps) {
    // The reasons that can be ticked together (any combined type's), and the combined types themselves.
    const combinable = new Set(options.flatMap((option) => option.combines));
    const choices: MainChoice[] = [];
    for (const option of options) {
        if (option.combines.length > 0) {
            continue; // shown as its reasons ticked, never as a card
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
    // The ticked reasons: a combined type's reasons, else the saved type.
    const ticked = current === undefined ? [] : current.combines.length > 0 ? current.combines : [current.code];
    const savedKey = current ? (current.group === null ? current.code : `group-${current.group}`) : null;
    const selectedKey = openGroup ?? savedKey;
    const selected = choices.find((choice) => choice.key === selectedKey);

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
            if (current !== undefined) {
                onChange('');
            }

            return;
        }
        setOpenGroup(null);
        onChange(choice.key);
    };

    const chooseMember = (code: string) => {
        setOpenGroup(null);
        onChange(code);
    };

    // A reason ticked or unticked. Only the reasons that combine stay ticked together: ticking one
    // replaces a radio reason (Not Awarded). If the server sends no combined type for the ticked pair
    // (not migrated yet), the box just ticked replaces the other, so a click always does something.
    const toggleMember = (code: string, checked: boolean) => {
        const kept = ticked.filter((c) => c !== code && combinable.has(c));
        const wanted = checked ? [...kept, code] : kept;
        const next = wanted.length > 1 && combinedFor(options, wanted) === undefined ? [code] : wanted;
        if (next.length === 0) {
            // Nothing ticked: the group stays open and the type is cleared, as a group card chosen before a reason.
            setOpenGroup(selectedKey);
            onChange('');

            return;
        }
        const nextCode = next.length === 1 ? next[0] : combinedFor(options, next)?.code;
        if (nextCode !== undefined) {
            chooseMember(nextCode);
        }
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
                <fieldset className="fieldset border-primary/30 min-w-0 gap-2 border-l-2 py-0 pl-4">
                    <legend className="fieldset-legend pt-0 text-sm capitalize">{selected.label} Reason</legend>
                    {openGroup !== null && <p className="text-base-content/70 text-sm">Choose the reason for the {selected.label} request.</p>}
                    {selected.members.some((option) => combinable.has(option.code)) ? (
                        <>
                            <p id={`${ID}-combine`} className="text-base-content/70 text-sm">
                                {combineHint(selected.members, combinable)}
                            </p>
                            <RadioStack className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3">
                                {selected.members.map((option) =>
                                    combinable.has(option.code) ? (
                                        <CheckOption
                                            key={option.code}
                                            id={`${ID}-${option.code}`}
                                            value={option.code}
                                            checked={ticked.includes(option.code)}
                                            onChange={toggleMember}
                                            describedBy={`${ID}-combine`}
                                            label={<span className="capitalize">{memberLabel(option)}</span>}
                                            icon={iconSquare(option.icon ? ICONS[option.icon] : undefined, 'sm', true)}
                                        />
                                    ) : (
                                        <RadioOption
                                            key={option.code}
                                            id={`${ID}-${option.code}`}
                                            name={ID}
                                            value={option.code}
                                            checked={value === option.code}
                                            onChange={chooseMember}
                                            label={<span className="capitalize">{memberLabel(option)}</span>}
                                            icon={iconSquare(option.icon ? ICONS[option.icon] : undefined, 'sm')}
                                        />
                                    ),
                                )}
                            </RadioStack>
                        </>
                    ) : (
                        <RadioStack className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3">
                            {selected.members.map((option) => (
                                <RadioOption
                                    key={option.code}
                                    id={`${ID}-${option.code}`}
                                    name={ID}
                                    value={option.code}
                                    checked={value === option.code}
                                    onChange={chooseMember}
                                    label={<span className="capitalize">{memberLabel(option)}</span>}
                                    required
                                    icon={iconSquare(option.icon ? ICONS[option.icon] : undefined, 'sm')}
                                />
                            ))}
                        </RadioStack>
                    )}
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
