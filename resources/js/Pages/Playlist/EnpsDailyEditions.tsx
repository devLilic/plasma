import React, {useEffect, useMemo, useState} from 'react';
import axios from 'axios';
import {ArrowPathIcon, CalendarDaysIcon} from '@heroicons/react/24/outline';
import {router} from '@inertiajs/react';

interface LocalEditionPlaylist {
    id: number;
    title: string;
    workAt: string | null;
}

interface ImportedPlaylist {
    id: number;
    title: string;
    url: string;
}

interface CatalogPlaylist {
    title: string;
    path: string;
    guid: string;
    workAt: string | null;
    existingPlaylist: ImportedPlaylist | null;
}

interface EditionGroup {
    title: string;
    playlists: LocalEditionPlaylist[];
    recoverable: boolean;
}

interface DisplayPlaylist {
    key: string;
    title: string;
    workAt: string | null;
    localId: number | null;
    catalogPlaylist: CatalogPlaylist | null;
}

interface Props {
    editions: EditionGroup[];
    onImport: (title: string) => void;
}

export default function EnpsDailyEditions({editions, onImport}: Props) {
    const [catalog, setCatalog] = useState<CatalogPlaylist[]>([]);
    const [catalogLoaded, setCatalogLoaded] = useState(false);
    const [catalogError, setCatalogError] = useState('');
    const [busyKey, setBusyKey] = useState<string | null>(null);
    const [error, setError] = useState('');

    useEffect(() => {
        let active = true;
        setCatalogError('');
        axios.post<{playlists: CatalogPlaylist[]}>(route('playlists.enps.today-catalog'))
            .then(response => {
                if (active) setCatalog(response.data.playlists ?? []);
            })
            .catch(() => {
                if (active) setCatalogError('Lista ENPS nu a putut fi verificată. Edițiile importate rămân disponibile.');
            })
            .finally(() => {
                if (active) setCatalogLoaded(true);
            });

        return () => { active = false; };
    }, [editions]);

    const displayGroups = useMemo(() => editions.map(group => {
        const matchingCatalog = catalog.filter(item => normalizeTitle(item.title) === normalizeTitle(group.title));
        const localIds = new Set(editions.flatMap(edition => edition.playlists.map(playlist => playlist.id)));
        const displayed: DisplayPlaylist[] = matchingCatalog.map(item => item.existingPlaylist && localIds.has(item.existingPlaylist.id)
            ? {
                key: `local:${item.existingPlaylist.id}`,
                title: item.existingPlaylist.title,
                workAt: item.workAt,
                localId: item.existingPlaylist.id,
                catalogPlaylist: item,
            }
            : {
                key: `enps:${item.path}:${item.guid}`,
                title: item.title,
                workAt: item.workAt,
                localId: null,
                catalogPlaylist: item,
            });
        const displayedIds = new Set(displayed.filter(item => item.localId !== null).map(item => item.localId));

        group.playlists.forEach(item => {
            if (!displayedIds.has(item.id)) {
                displayed.push({
                    key: `local:${item.id}`,
                    title: item.title,
                    workAt: item.workAt,
                    localId: item.id,
                    catalogPlaylist: null,
                });
            }
        });

        displayed.sort((left, right) => (left.workAt ?? '').localeCompare(right.workAt ?? ''));

        return {...group, displayPlaylists: displayed};
    }), [catalog, editions]);

    const refreshEdition = (playlist: DisplayPlaylist) => {
        if (busyKey !== null || playlist.localId === null) return;
        setError('');
        setBusyKey(playlist.key);
        router.post(route('playlists.refresh-parsing', playlist.localId), {fromToday: true}, {
            onError: errors => setError(errors.playlist ?? 'Playlistul nu a putut fi actualizat din ENPS.'),
            onFinish: () => setBusyKey(null),
        });
    };

    const importEdition = async (playlist: DisplayPlaylist) => {
        const source = playlist.catalogPlaylist;
        if (busyKey !== null || source === null) return;
        setError('');
        setBusyKey(playlist.key);
        try {
            const response = await axios.post<{playlist: ImportedPlaylist}>(route('playlists.enps.import'), {
                guid: source.guid,
                path: source.path,
            });
            router.visit(response.data.playlist.url || route('playlists.show', response.data.playlist.id));
        } catch (reason) {
            if (axios.isAxiosError(reason) && reason.response?.status === 409) {
                const duplicate = (reason.response.data as {duplicate?: ImportedPlaylist}).duplicate;
                if (duplicate) {
                    router.visit(duplicate.url || route('playlists.show', duplicate.id));
                    return;
                }
            }
            const responseMessage = axios.isAxiosError(reason)
                ? (reason.response?.data as {error?: {message?: string}} | undefined)?.error?.message
                : undefined;
            setError(responseMessage || 'Playlistul nu a putut fi importat din ENPS. Încearcă din nou.');
        } finally {
            setBusyKey(null);
        }
    };

    return (
        <section className="ios-card overflow-hidden" aria-labelledby="enps-daily-editions-title">
            <div className="ios-card-header !min-h-0 !py-3">
                <div className="flex items-center gap-3">
                    <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-[14px] bg-[#2878ff]/10 text-[#2878ff]">
                        <CalendarDaysIcon className="h-4 w-4"/>
                    </span>
                    <div>
                        <h2 id="enps-daily-editions-title" className="ios-section-title">Astăzi</h2>
                    </div>
                </div>
            </div>

            {catalogError && <p role="status" className="mx-4 mb-3 rounded-xl bg-[#f3f5f8] px-3 py-2 text-xs text-[#65728a]">{catalogError}</p>}
            {error && <p role="alert" className="mx-4 mb-3 rounded-xl bg-[#ff3b30]/10 px-3 py-2 text-sm text-[#c9342f]">{error}</p>}

            {displayGroups.length === 0 ? (
                <div className="px-5 pb-5 text-sm text-[#8e8e93]">Nu sunt configurate emisiuni pentru ziua de astăzi.</div>
            ) : (
                <div className="divide-y divide-[#e5e5ea]">
                    {displayGroups.map(group => (
                        <div key={group.title} className="px-4 py-3">
                            {group.displayPlaylists.length === 0 ? (
                                <div className="flex flex-wrap items-center justify-between gap-3 py-1">
                                    <p className="text-sm text-[#8e8e93]">
                                        {catalogLoaded ? `${group.title}: nicio ediție ENPS găsită pentru astăzi.` : 'Se verifică edițiile ENPS…'}
                                    </p>
                                    {group.recoverable && <button type="button" onClick={() => onImport(group.title)} className="min-h-9 rounded-full border border-[#2878ff]/25 bg-[#2878ff]/[0.06] px-3.5 text-xs font-semibold text-[#286ee7] transition hover:bg-[#2878ff]/[0.12] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2878ff]">Reimportă ediția ștearsă</button>}
                                </div>
                            ) : (
                                <>
                                    <ul className="space-y-1">
                                        {group.displayPlaylists.map(playlist => {
                                            const refreshing = busyKey === playlist.key;
                                            const suffix = playlist.workAt ? ` [${playlist.workAt}]` : '';
                                            const displayTitle = suffix && playlist.title.endsWith(suffix)
                                                ? playlist.title.slice(0, -suffix.length)
                                                : playlist.title;
                                            const activate = () => playlist.localId !== null
                                                ? refreshEdition(playlist)
                                                : importEdition(playlist);

                                            return (
                                                <li key={playlist.key}>
                                                    <button type="button" onClick={activate} disabled={busyKey !== null} className="flex min-h-10 w-full items-center gap-2 rounded-xl px-2.5 py-2 text-left text-sm font-semibold text-[#286ee7] transition hover:bg-[#2878ff]/[0.06] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2878ff] disabled:cursor-wait disabled:opacity-60" aria-label={`${refreshing ? 'Se actualizează' : playlist.localId !== null ? 'Actualizează și deschide' : 'Importă și deschide'} ${playlist.title}`}>
                                                        <ArrowPathIcon className={`h-4 w-4 shrink-0 ${refreshing ? 'animate-spin' : ''}`}/>
                                                        <span className="min-w-0 flex-1 whitespace-normal break-words">{displayTitle}</span>
                                                        {playlist.workAt && <span className="shrink-0 pt-0.5 text-xs font-medium text-[#8e8e93]">{playlist.workAt}</span>}
                                                        {refreshing && <span className="sr-only">Se actualizează ediția din ENPS…</span>}
                                                    </button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                    {group.recoverable && <button type="button" onClick={() => onImport(group.title)} className="ml-2 mt-2 min-h-8 rounded-full border border-[#2878ff]/20 px-3 text-xs font-semibold text-[#286ee7] transition hover:bg-[#2878ff]/[0.06] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2878ff]">Reimportă ediția ștearsă</button>}
                                </>
                            )}
                        </div>
                    ))}
                </div>
            )}
        </section>
    );
}

const normalizeTitle = (title: string): string => title.trim().replace(/\s+/g, ' ').toLocaleLowerCase();
