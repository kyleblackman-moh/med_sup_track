import { APP_BRAND, AppLogoMark } from '@/components/app-logo';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { Check, Info, Shield, ShieldCheck } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';

const HIGHLIGHTS = [
    'CMO triage, technical review & non-objection letters',
    'Authorised vendor submissions & quotation tracking',
    'Protected by single-use 6-digit email verification',
];

const PILL =
    'badge badge-lg bg-base-100/90 text-base-content border-base-300 h-auto min-h-7 gap-2 rounded-full px-3 py-1 text-xs font-semibold shadow-sm';

/** The time in Port of Spain, e.g. "08:15 AM", kept right while the page is open. */
function PortOfSpainClock() {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const timer = window.setInterval(() => setNow(new Date()), 1000);
        return () => window.clearInterval(timer);
    }, []);

    const time = new Intl.DateTimeFormat('en-US', {
        timeZone: 'America/Port_of_Spain',
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
    }).format(now);

    return (
        <span className={cn(PILL, 'font-mono font-medium')}>
            <span>Port of Spain</span>
            <span aria-hidden="true">·</span>
            <time>{time}</time>
        </span>
    );
}

/** Two thin rings that frame a corner. Decorative. */
function Rings({ className }: { className: string }) {
    return (
        <span aria-hidden="true" className={cn('pointer-events-none absolute aspect-square rounded-full border', className)}>
            <span className="absolute inset-1/6 rounded-full border border-inherit" />
        </span>
    );
}

/**
 * Behind the card: the corridor photo when the server has it, else frosted
 * glass panels drawn in theme colours; then the slate-to-teal wash, the grid
 * and the rings. Decorative: hidden from assistive tech and clipped.
 */
function Backdrop({ photo }: { photo: string | null }) {
    return (
        <div aria-hidden="true" className="bg-base-200 pointer-events-none absolute inset-0 -z-10 overflow-hidden">
            {photo ? (
                <img src={photo} alt="" className="absolute inset-0 size-full object-cover" />
            ) : (
                <svg
                    className="text-secondary absolute inset-0 size-full"
                    viewBox="0 0 800 900"
                    preserveAspectRatio="xMidYMid slice"
                    fill="currentColor"
                >
                    <path d="M60 290 130 262V668L60 648Z" opacity=".1" />
                    <path d="M142 257 232 221V706L142 674Z" opacity=".13" />
                    <path d="M246 215 372 165V760L246 712Z" opacity=".1" />
                    <path d="M388 158 570 86V836L388 766Z" opacity=".15" />
                    <path d="M588 79 800 -5V926L588 843Z" opacity=".2" />
                    <path d="M0 640 800 960V900H0Z" opacity=".08" />
                    <path d="M588 420 800 200V400L588 620Z" className="text-base-100" opacity=".35" />
                    <path d="M388 420 570 240V350L388 530Z" className="text-base-100" opacity=".3" />
                </svg>
            )}
            <div className="from-base-100/60 via-base-200/40 to-secondary/30 absolute inset-0 bg-linear-to-br" />
            <div className="text-secondary/10 absolute inset-0 bg-[linear-gradient(to_right,currentColor_1px,transparent_1px),linear-gradient(to_bottom,currentColor_1px,transparent_1px)] bg-[size:2.25rem_2.25rem]" />
            <Rings className="border-secondary/40 bg-secondary/5 -top-32 -right-32 w-96" />
            <Rings className="border-secondary/40 bg-secondary/5 -bottom-56 -left-12 w-96" />
        </div>
    );
}

/** The crest when the server has it, else a shield; then the Government's and the Ministry's names. */
function MinistryName({ logo }: { logo: string | null }) {
    return (
        <div className="flex items-center justify-center gap-3">
            {logo ? (
                <AppLogoMark className="size-10" />
            ) : (
                <span aria-hidden="true" className="bg-primary text-primary-content grid size-9 shrink-0 place-items-center rounded-full">
                    <Shield className="size-4" />
                </span>
            )}
            <p className="border-base-300 grid grow-0 border-l pl-3 text-xs leading-snug">
                <span className="font-semibold">Government of the Republic of Trinidad &amp; Tobago</span>
                <span className="text-sm">{APP_BRAND.descriptor}</span>
            </p>
        </div>
    );
}

/**
 * The frame of the sign-in and other account pages (Kyle's design, 2026-12-17):
 * the navy panel (5 of 12 columns) says what the system is; beside it (7 of 12)
 * the card stands on the backdrop, between a bar of pills and the notice. Below
 * lg the panel is a short band on top, without the highlights.
 *
 * The pills only say what is known: `operational` is checked by the server (null
 * once signed in: no pill), the clock is live, and Secure Connection shows only
 * over https.
 */
export function SignInShell({ children, notice }: { children: ReactNode; notice: ReactNode }) {
    const { brand, operational } = usePage<SharedData>().props;
    const secure = window.location.protocol === 'https:';

    return (
        <div className="bg-base-100 text-base-content flex min-h-svh flex-col font-sans antialiased lg:grid lg:grid-cols-12">
            <aside className="bg-primary text-primary-content border-secondary relative isolate flex flex-col overflow-hidden border-b-4 px-6 py-8 lg:col-span-5 lg:border-r-4 lg:border-b-0 lg:px-10 lg:py-12 xl:px-14">
                <Rings className="border-secondary/40 -top-40 -right-24 -z-10 w-80" />

                <div className="lg:my-auto">
                    <p className="text-accent text-xs font-semibold tracking-widest uppercase">Medication &amp; Medical Supplies</p>
                    <p className="font-display mt-2 text-2xl leading-tight font-bold text-balance lg:mt-4 lg:text-4xl">
                        Non Objection Request Management System
                    </p>
                    <p className="text-accent mt-4 hidden max-w-md text-sm leading-relaxed lg:block">
                        Centralised procurement application for tracking of medical drugs, Chief Medical Officer triage, and authorised vendor
                        submissions.
                    </p>
                    <ul className="mt-8 hidden gap-4 lg:grid">
                        {HIGHLIGHTS.map((text) => (
                            <li key={text} className="flex items-center gap-3 text-sm">
                                <span className="bg-secondary/50 grid size-6 shrink-0 place-items-center rounded-full">
                                    <Check className="size-3.5" aria-hidden="true" />
                                </span>
                                {text}
                            </li>
                        ))}
                    </ul>
                </div>

                <p className="text-accent mt-8 hidden text-xs lg:block">
                    {APP_BRAND.descriptor}, {APP_BRAND.country}
                </p>
            </aside>

            <div className="relative isolate flex flex-1 flex-col items-center gap-8 px-4 py-6 lg:col-span-7 lg:px-12 lg:py-9">
                <Backdrop photo={brand.photo} />

                <div className="flex w-full flex-wrap items-center justify-center gap-2 sm:justify-between">
                    {operational !== null && (
                        <span className={PILL}>
                            <span className={cn('status', operational ? 'status-success' : 'status-warning')} aria-hidden="true" />
                            {operational ? 'All Procurement Services Operational' : 'Some Services Are Unavailable'}
                        </span>
                    )}
                    <span className="flex flex-wrap justify-center gap-2 sm:ml-auto">
                        <PortOfSpainClock />
                        {secure && (
                            <span className={PILL}>
                                <ShieldCheck className="text-secondary size-3.5" aria-hidden="true" />
                                Secure Connection
                            </span>
                        )}
                    </span>
                </div>

                <main className="card bg-base-100 border-secondary my-auto w-full max-w-md border-t-4 shadow-xl">
                    <div className="card-body gap-0 p-6 sm:p-8">
                        <MinistryName logo={brand.logo} />
                        <div className="mt-5">{children}</div>
                    </div>
                </main>

                <p className={cn(PILL, 'max-w-full text-center font-medium')}>
                    <Info className="text-secondary size-3.5 shrink-0" aria-hidden="true" />
                    <span>{notice}</span>
                </p>
            </div>
        </div>
    );
}
