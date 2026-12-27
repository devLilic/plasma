import {useEffect, useRef, useState} from 'react';
import type {MosSequenceRow} from '@/Components/Articles/mosSequence';
import type {MosPlaybackState} from '@/Components/Articles/useLBPortalController';
import {mosPlaybackKey, mosPlaybackSourceForRow} from '@/Utils/mosPlaybackSnapshot';

export interface PinnedMosRows {top: string[]; bottom: string[]}

export function locatePinnedMosRows(
    rows: {key: string; top: number; bottom: number}[], viewportTop: number, viewportBottom: number,
): PinnedMosRows {
    const result: PinnedMosRows = {top: [], bottom: []};
    for (const row of rows) {
        if (row.top < viewportTop) result.top.push(row.key);
        else if (row.bottom > viewportBottom) result.bottom.push(row.key);
    }
    return result;
}

export function usePinnedMosRows(live: boolean, sequence: MosSequenceRow[], states: Record<string, MosPlaybackState>, article: {id: number; playlist_id: number; mos_playback_ids?: Record<string, string>} | null = null) {
    const scrollRef = useRef<HTMLDivElement>(null);
    const [pinned, setPinned] = useState<PinnedMosRows>({top: [], bottom: []});
    const seen = new Set<string>();
    const activeKeys = sequence.flatMap(row => {
        if (!live || row.kind !== 'mos' || !row.object) return [];
        const source = mosPlaybackSourceForRow(article, row.key);
        const key = source ? mosPlaybackKey(source) : row.object.objectKey || row.object.commandId;
        if (!states[key]?.onAir || (states[key].template && states[key].template !== row.object.slug) || seen.has(key)) return [];
        seen.add(key);
        return [row.key];
    });
    const signature = JSON.stringify(activeKeys);

    useEffect(() => {
        const viewport = scrollRef.current;
        const keys: string[] = JSON.parse(signature);
        if (!viewport || !keys.length) {
            setPinned(previous => previous.top.length || previous.bottom.length ? {top: [], bottom: []} : previous);
            return;
        }
        const wanted = new Set(keys);
        let frame = 0;
        const measure = () => {
            frame = 0;
            const bounds = viewport.getBoundingClientRect();
            const topStack = viewport.parentElement?.querySelector<HTMLElement>('.mos-pinned-top');
            const bottomStack = viewport.parentElement?.querySelector<HTMLElement>('.mos-pinned-bottom');
            const visibleTop = bounds.top + (topStack?.offsetHeight ?? 0);
            const visibleBottom = bounds.bottom - (bottomStack?.offsetHeight ?? 0);
            const rows = Array.from(viewport.querySelectorAll<HTMLElement>('[data-sequence-key]'))
                .filter(element => wanted.has(element.dataset.sequenceKey || ''))
                .map(element => {
                    const rect = element.getBoundingClientRect();
                    return {key: element.dataset.sequenceKey!, top: rect.top, bottom: rect.bottom};
                });
            const next = locatePinnedMosRows(rows, visibleTop, visibleBottom);
            setPinned(previous => JSON.stringify(previous) === JSON.stringify(next) ? previous : next);
        };
        const schedule = () => { if (!frame) frame = window.requestAnimationFrame(measure); };
        measure();
        viewport.addEventListener('scroll', schedule, {passive: true});
        window.addEventListener('resize', schedule);
        const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(schedule) : null;
        observer?.observe(viewport);
        viewport.querySelectorAll('[data-sequence-key]').forEach(element => observer?.observe(element));
        viewport.parentElement?.querySelectorAll('.mos-pinned-stack').forEach(element => observer?.observe(element));
        return () => {
            viewport.removeEventListener('scroll', schedule);
            window.removeEventListener('resize', schedule);
            observer?.disconnect();
            if (frame) window.cancelAnimationFrame(frame);
        };
    }, [signature, pinned]);
    return {scrollRef, pinned: live ? pinned : {top: [], bottom: []}};
}
