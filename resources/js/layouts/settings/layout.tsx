import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { cn } from '@/lib/utils';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { type PropsWithChildren } from 'react';
import { useTranslation } from 'react-i18next';

const sidebarNavItems: NavItem[] = [
    {
        title: 'Profile',
        href: '/settings/profile',
        icon: null,
    },
    {
        title: 'Password',
        href: '/settings/password',
        icon: null,
    },
    {
        title: 'Appearance',
        href: '/settings/appearance',
        icon: null,
    },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const { t } = useTranslation();  // Using the translation hook
    const { auth } = usePage<SharedData>().props;
    // Settings → AI (provider and API keys): the SuperAdmin only.
    const navItems = auth.access?.superAdmin ? [...sidebarNavItems, { title: 'AI', href: '/settings/ai', icon: null }] : sidebarNavItems;

    // When server-side rendering, we only render the layout on the client...
    if (typeof window === 'undefined') {
        return null;
    }

    const currentPath = window.location.pathname;

    return (
        <div className="mx-auto w-full max-w-7xl p-4 md:p-6">
            <Heading title={t('settings_layout.title')} description={t('settings_layout.description')} />

            <div className="flex flex-col space-y-8 lg:flex-row lg:space-y-0 lg:space-x-12">
                <aside className="w-full max-w-xl lg:w-48">
                    <nav className="glass-pill flex gap-1 p-1 lg:flex-col lg:rounded-[22px]">
                        {navItems.map((item, index) => (
                            <Button
                                key={`${item.href}-${index}`}
                                size="sm"
                                variant="ghost"
                                asChild
                                className={cn('h-9 flex-1 justify-center rounded-full border border-transparent px-4 text-sm font-medium text-muted-foreground hover:bg-accent hover:text-foreground lg:w-full lg:flex-none lg:justify-start', {
                                    'bg-glass-thumb border-glass-edge font-semibold text-foreground shadow-glass-pill': currentPath === item.href,
                                })}
                            >
                                <Link href={item.href} prefetch>
                                    {t(`settings_layout.${item.title.toLowerCase()}`)}
                                </Link>
                            </Button>
                        ))}
                    </nav>
                </aside>

                <Separator className="my-6 md:hidden" />

                <div className="glass flex-1 rounded-[28px] p-6 md:max-w-2xl">
                    <section className="max-w-xl space-y-12">{children}</section>
                </div>
            </div>
        </div>
    );
}
