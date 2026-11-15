import React, {useState} from 'react';
import {CheckCircleIcon, ClockIcon, QueueListIcon, XMarkIcon} from '@heroicons/react/24/outline';
import {useForm} from '@inertiajs/react';

interface ImportSettings {
    titles: string[];
    runAt: string;
}

interface SyncStatus {
    status: string | null;
    lastAttemptAt: string | null;
    lastSuccessAt: string | null;
    message: string | null;
}

interface Props {
    importSettings: ImportSettings;
    weekdayLineups: Record<string, string[]>;
    syncStatus: SyncStatus;
}

const weekdays = [
    {key: '1', label: 'Luni'},
    {key: '2', label: 'Marți'},
    {key: '3', label: 'Miercuri'},
    {key: '4', label: 'Joi'},
    {key: '5', label: 'Vineri'},
    {key: '6', label: 'Sâmbătă'},
    {key: '7', label: 'Duminică'},
];

function formatDate(value: string | null) {
    if (!value) return '—';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? value : date.toLocaleString('ro-RO');
}

export default function EnpsScheduledPlaylistSettings({importSettings, weekdayLineups, syncStatus}: Props) {
    const [newTitle, setNewTitle] = useState('');
    const imports = useForm({titles: importSettings.titles, runAt: importSettings.runAt});
    const lineup = useForm({weekdays: Object.fromEntries(weekdays.map(day => [day.key, weekdayLineups[day.key] ?? []])) as Record<string, string[]>});

    const addTitle = () => {
        const title = newTitle.trim();
        if (!title || imports.data.titles.some(item => item.toLocaleLowerCase('ro-RO') === title.toLocaleLowerCase('ro-RO'))) return;
        imports.setData('titles', [...imports.data.titles, title]);
        setNewTitle('');
    };

    const removeTitle = (title: string) => {
        imports.setData('titles', imports.data.titles.filter(item => item !== title));
        lineup.setData('weekdays', Object.fromEntries(weekdays.map(day => [
            day.key,
            (lineup.data.weekdays[day.key] ?? []).filter(item => item !== title),
        ])));
    };

    const toggleWeekdayTitle = (day: string, title: string, checked: boolean) => {
        const current = lineup.data.weekdays[day] ?? [];
        const next = checked ? [...current, title] : current.filter(item => item !== title);
        lineup.setData('weekdays', {...lineup.data.weekdays, [day]: next});
    };

    const saveImports = (event: React.FormEvent) => {
        event.preventDefault();
        imports.patch(route('profile.enps-scheduled-import.update'), {preserveScroll: true});
    };

    const saveLineup = (event: React.FormEvent) => {
        event.preventDefault();
        lineup.patch(route('profile.enps-weekday-lineup.update'), {preserveScroll: true});
    };

    const statusLabel = syncStatus.status === 'completed'
        ? 'Sincronizarea programată a fost finalizată.'
        : syncStatus.status === 'running'
            ? 'Sincronizarea este în desfășurare.'
            : syncStatus.status === 'pending'
                ? 'Mai sunt ediții de importat; sincronizarea continuă treptat.'
            : syncStatus.status === 'failed'
                ? 'Ultima sincronizare a întâmpinat o eroare.'
                : 'Sincronizarea automată nu a rulat încă.';

    return (
        <>
            <section className="ios-card overflow-hidden">
                <div className="ios-card-header items-start gap-4">
                    <div className="flex min-w-0 gap-3">
                        <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-[#2878ff]/10 text-[#2878ff]">
                            <ClockIcon className="h-6 w-6"/>
                        </span>
                        <div>
                            <h2 className="ios-section-title">Import programat din ENPS</h2>
                            <p className="mt-1 text-sm leading-5 text-[#8e8e93]">
                                Plasma verifică edițiile noi la ora aleasă și importă doar playlisturile care lipsesc.
                            </p>
                        </div>
                    </div>
                </div>

                <form onSubmit={saveImports} className="space-y-4 border-t border-[#e5e5ea] p-5">
                    <div>
                        <div className="flex flex-wrap gap-2" aria-label="Denumiri de emisiuni ENPS selectate">
                            {imports.data.titles.map(title => (
                                <span key={title} className="inline-flex items-center gap-1.5 rounded-full bg-[#2878ff]/10 py-1.5 pl-3 pr-1.5 text-sm font-semibold text-[#286ee7] ring-1 ring-inset ring-[#2878ff]/15">
                                    {title}
                                    <button type="button" onClick={() => removeTitle(title)} className="flex h-6 w-6 items-center justify-center rounded-full transition hover:bg-[#2878ff]/15" aria-label={`Elimină ${title}`}>
                                        <XMarkIcon className="h-4 w-4"/>
                                    </button>
                                </span>
                            ))}
                            {imports.data.titles.length === 0 && <p className="text-sm text-[#8e8e93]">Adaugă cel puțin o denumire pentru a activa importul programat.</p>}
                        </div>

                        <label htmlFor="enps-scheduled-title" className="mb-2 mt-4 block text-sm font-semibold text-[#1c1c1e]">Denumire exactă din ENPS</label>
                        <div className="flex gap-2">
                            <input id="enps-scheduled-title" type="text" value={newTitle} onChange={event => setNewTitle(event.target.value)} onKeyDown={event => {if (event.key === 'Enter') {event.preventDefault(); addTitle();}}} maxLength={200} placeholder="Exemplu: Telejurnal 1300" className="min-w-0 flex-1 rounded-xl border-0 bg-[#f2f2f7] px-4 py-3 text-sm text-[#1c1c1e] ring-1 ring-inset ring-transparent focus:bg-white focus:ring-[#007aff]"/>
                            <button type="button" onClick={addTitle} disabled={!newTitle.trim()} className="rounded-xl bg-[#f2f2f7] px-4 py-3 text-sm font-semibold text-[#007aff] transition hover:bg-[#e9e9ef] disabled:cursor-not-allowed disabled:opacity-40">Adaugă</button>
                        </div>
                        {imports.errors.titles && <p role="alert" className="mt-2 text-sm text-[#ff3b30]">{imports.errors.titles}</p>}
                        <p className="mt-2 text-xs leading-5 text-[#8e8e93]">Titlul playlistului din ENPS trebuie să corespundă denumirii configurate. Edițiile deja importate sunt sărite după identificatorii ENPS.</p>
                    </div>

                    <div className="max-w-xs">
                        <label htmlFor="enps-scheduled-time" className="mb-2 block text-sm font-semibold text-[#1c1c1e]">Ora verificării zilnice</label>
                        <input id="enps-scheduled-time" type="time" required value={imports.data.runAt} onChange={event => imports.setData('runAt', event.target.value)} className="w-full rounded-xl border-0 bg-[#f2f2f7] px-4 py-3 text-sm text-[#1c1c1e] ring-1 ring-inset ring-transparent focus:bg-white focus:ring-[#007aff]"/>
                        {imports.errors.runAt && <p role="alert" className="mt-2 text-sm text-[#ff3b30]">{imports.errors.runAt}</p>}
                    </div>

                    <div className="rounded-2xl bg-[#f7f8fa] p-4 text-sm text-[#4f5f78]" role="status">
                        <p className="font-semibold text-[#1c1c1e]">{statusLabel}</p>
                        <p className="mt-1">Ultima încercare: {formatDate(syncStatus.lastAttemptAt)}</p>
                        <p>Ultima reușită: {formatDate(syncStatus.lastSuccessAt)}</p>
                        {syncStatus.message && <p className="mt-2 text-[#65728a]">{syncStatus.message}</p>}
                    </div>

                    <div className="flex items-center justify-between gap-4">
                        <span className="min-h-5 text-sm text-[#248a3d]">{imports.recentlySuccessful && <span className="flex items-center gap-2"><CheckCircleIcon className="h-5 w-5"/>Setările de import au fost salvate.</span>}</span>
                        <button type="submit" disabled={imports.processing} className="ios-primary-button disabled:cursor-wait disabled:opacity-50">{imports.processing ? 'Se salvează…' : 'Salvează importul'}</button>
                    </div>
                </form>
            </section>

            <section className="ios-card overflow-hidden">
                <div className="ios-card-header items-start gap-4">
                    <div className="flex min-w-0 gap-3">
                        <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-2xl bg-[#34c759]/10 text-[#248a3d]">
                            <QueueListIcon className="h-6 w-6"/>
                        </span>
                        <div>
                            <h2 className="ios-section-title">Emisiuni pe zilele săptămânii</h2>
                            <p className="mt-1 text-sm leading-5 text-[#8e8e93]">Alege emisiunile care apar în lista de lucru din pagina principală în fiecare zi.</p>
                        </div>
                    </div>
                </div>
                <form onSubmit={saveLineup} className="space-y-4 border-t border-[#e5e5ea] p-5">
                    {imports.data.titles.length === 0 ? (
                        <p className="text-sm text-[#8e8e93]">Adaugă mai întâi denumirile emisiunilor în secțiunea de mai sus.</p>
                    ) : (
                        <div className="space-y-3">
                            {weekdays.map(day => (
                                <fieldset key={day.key} className="rounded-2xl border border-[#e5e5ea] p-4">
                                    <legend className="px-1 text-sm font-semibold text-[#1c1c1e]">{day.label}</legend>
                                    <div className="flex flex-wrap gap-x-5 gap-y-3">
                                        {imports.data.titles.map(title => (
                                            <label key={title} className="inline-flex min-h-8 items-center gap-2 text-sm text-[#4f5f78]">
                                                <input type="checkbox" checked={(lineup.data.weekdays[day.key] ?? []).includes(title)} onChange={event => toggleWeekdayTitle(day.key, title, event.target.checked)} className="h-4 w-4 rounded border-[#c7c7cc] text-[#007aff] focus:ring-[#007aff]"/>
                                                <span>{title}</span>
                                            </label>
                                        ))}
                                    </div>
                                </fieldset>
                            ))}
                        </div>
                    )}
                    {lineup.errors.weekdays && <p role="alert" className="text-sm text-[#ff3b30]">{lineup.errors.weekdays}</p>}
                    <div className="flex items-center justify-between gap-4">
                        <span className="min-h-5 text-sm text-[#248a3d]">{lineup.recentlySuccessful && <span className="flex items-center gap-2"><CheckCircleIcon className="h-5 w-5"/>Programul săptămânal a fost salvat.</span>}</span>
                        <button type="submit" disabled={lineup.processing || imports.data.titles.length === 0} className="ios-primary-button disabled:cursor-wait disabled:opacity-50">{lineup.processing ? 'Se salvează…' : 'Salvează programul'}</button>
                    </div>
                </form>
            </section>
        </>
    );
}
