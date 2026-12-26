import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { type BreadcrumbItem } from '@/types';
import { Transition } from '@headlessui/react';
import { Head, useForm } from '@inertiajs/react';
import axios from 'axios';
import { FormEventHandler, useState } from 'react';
import { useTranslation } from 'react-i18next';

type Provider = 'claude' | 'gemini' | 'openai';

interface ProviderKey {
    source: 'settings' | 'env' | null;
    hint: string | null;
}

interface Props {
    textProvider: Provider;
    importProvider: Provider;
    providers: Record<Provider, ProviderKey>;
}

const PROVIDERS: { id: Provider; name: string; placeholder: string }[] = [
    { id: 'openai', name: 'OpenAI', placeholder: 'sk-...' },
    { id: 'claude', name: 'Claude (Anthropic)', placeholder: 'sk-ant-...' },
    { id: 'gemini', name: 'Gemini (Google)', placeholder: 'AIza...' },
];

const breadcrumbs: BreadcrumbItem[] = [{ title: 'AI settings', href: '/settings/ai' }];

export default function AiSettings({ textProvider, importProvider, providers }: Props) {
    const { t } = useTranslation();
    const { data, setData, put, processing, errors, recentlySuccessful } = useForm({
        text_provider: textProvider,
        import_provider: importProvider,
        keys: { openai: '', claude: '', gemini: '' } as Record<Provider, string>,
        clear: [] as Provider[],
    });
    const [tests, setTests] = useState<Partial<Record<Provider, { loading?: boolean; ok?: boolean; message?: string }>>>({});

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        put(route('ai-settings.update'), {
            preserveScroll: true,
            onSuccess: () => {
                setData((d) => ({ ...d, keys: { openai: '', claude: '', gemini: '' }, clear: [] }));
                setTests({});
            },
        });
    };

    const test = async (provider: Provider) => {
        setTests((s) => ({ ...s, [provider]: { loading: true } }));
        try {
            const res = await axios.post(route('ai-settings.test'), { provider, key: data.keys[provider] || null });
            setTests((s) => ({ ...s, [provider]: { ok: res.data.ok, message: res.data.message } }));
        } catch {
            setTests((s) => ({ ...s, [provider]: { ok: false, message: t('ai_settings.test_failed') } }));
        }
    };

    const providerSelect = (field: 'text_provider' | 'import_provider') => (
        <Select value={data[field]} onValueChange={(v) => setData(field, v as Provider)}>
            <SelectTrigger className="w-full">
                <span>{PROVIDERS.find((p) => p.id === data[field])?.name}</span>
            </SelectTrigger>
            <SelectContent>
                {PROVIDERS.map((p) => (
                    <SelectItem key={p.id} value={p.id}>
                        {p.name}
                        {!providers[p.id].source && ` — ${t('ai_settings.no_key')}`}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );

    const toggleClear = (provider: Provider, checked: boolean) =>
        setData('clear', checked ? [...data.clear, provider] : data.clear.filter((p) => p !== provider));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('ai_settings.title')} />

            <SettingsLayout>
                <form onSubmit={submit} className="space-y-10">
                    <div className="space-y-6">
                        <HeadingSmall title={t('ai_settings.provider_heading')} description={t('ai_settings.provider_description')} />

                        <div className="grid gap-2">
                            <Label>{t('ai_settings.text_provider')}</Label>
                            {providerSelect('text_provider')}
                            <p className="text-xs text-muted-foreground">{t('ai_settings.text_provider_hint')}</p>
                            <InputError message={errors.text_provider} />
                        </div>

                        <div className="grid gap-2">
                            <Label>{t('ai_settings.import_provider')}</Label>
                            {providerSelect('import_provider')}
                            <p className="text-xs text-muted-foreground">{t('ai_settings.import_provider_hint')}</p>
                            <InputError message={errors.import_provider} />
                        </div>
                    </div>

                    <div className="space-y-6">
                        <HeadingSmall title={t('ai_settings.keys_heading')} description={t('ai_settings.keys_description')} />

                        {PROVIDERS.map((p) => {
                            const info = providers[p.id];
                            const result = tests[p.id];
                            return (
                                <div key={p.id} className="grid gap-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <Label htmlFor={`key-${p.id}`}>{p.name}</Label>
                                        <span className="text-xs text-muted-foreground">
                                            {info.source === 'settings' && `${t('ai_settings.saved_here')} ${info.hint}`}
                                            {info.source === 'env' && `${t('ai_settings.from_env')} ${info.hint}`}
                                            {!info.source && t('ai_settings.no_key')}
                                        </span>
                                    </div>
                                    <div className="flex gap-2">
                                        <Input
                                            id={`key-${p.id}`}
                                            type="password"
                                            autoComplete="off"
                                            value={data.keys[p.id]}
                                            onChange={(e) => setData('keys', { ...data.keys, [p.id]: e.target.value })}
                                            placeholder={info.source ? t('ai_settings.keep_placeholder') : p.placeholder}
                                        />
                                        <Button
                                            type="button"
                                            variant="outline"
                                            disabled={(!info.source && !data.keys[p.id]) || result?.loading}
                                            onClick={() => test(p.id)}
                                        >
                                            {result?.loading ? t('ai_settings.testing') : t('ai_settings.test')}
                                        </Button>
                                    </div>
                                    {info.source === 'settings' && (
                                        <label className="flex items-center gap-2 text-xs text-muted-foreground">
                                            <Checkbox
                                                checked={data.clear.includes(p.id)}
                                                onCheckedChange={(c) => toggleClear(p.id, c === true)}
                                            />
                                            {t('ai_settings.clear_key')}
                                        </label>
                                    )}
                                    {result && !result.loading && (
                                        <p className={`text-xs break-words ${result.ok ? 'text-emerald-500' : 'text-red-500'}`}>
                                            {result.ok ? t('ai_settings.test_ok') : result.message}
                                        </p>
                                    )}
                                    <InputError message={(errors as Record<string, string>)[`keys.${p.id}`]} />
                                </div>
                            );
                        })}
                    </div>

                    <div className="flex items-center gap-4">
                        <Button disabled={processing}>{t('ai_settings.save')}</Button>
                        <Transition
                            show={recentlySuccessful}
                            enter="transition ease-in-out"
                            enterFrom="opacity-0"
                            leave="transition ease-in-out"
                            leaveTo="opacity-0"
                        >
                            <p className="text-sm text-muted-foreground">{t('ai_settings.saved')}</p>
                        </Transition>
                    </div>
                </form>
            </SettingsLayout>
        </AppLayout>
    );
}
