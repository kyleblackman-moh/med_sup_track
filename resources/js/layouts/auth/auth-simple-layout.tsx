import { SignInShell } from '@/layouts/auth/sign-in-shell';

interface AuthLayoutProps {
    children: React.ReactNode;
    name?: string;
    title?: string;
    description?: string;
}

/**
 * The other account pages (forgot and reset password, confirm, verify, the
 * sign-in code) in the sign-in page's frame: the page's title and description,
 * then its own content.
 */
export default function AuthSimpleLayout({ children, title, description }: AuthLayoutProps) {
    return (
        <SignInShell notice="Need help signing in? Contact ICT.">
            <div className="space-y-1 text-center">
                <h1 className="font-display text-2xl font-bold capitalize">{title}</h1>
                {description && <p className="text-base-content/70 text-sm">{description}</p>}
            </div>
            <div className="mt-6">{children}</div>
        </SignInShell>
    );
}
