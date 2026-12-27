import {useCallback, useEffect, useRef, useState} from 'react';
import {MosObject} from '@/types';
import {isPlaybackSnapshot, mosPlaybackKey, reconcileMosPlayback, type MosPlaybackState, type PlasmaMosSourceIdentity, type PlasmaPlaybackSnapshot} from '@/Utils/mosPlaybackSnapshot';

export type LBPortalStatus = 'loading' | 'ready' | 'unconfigured' | 'error';
export type MosPlaybackAction = 'PLAY' | 'RESUME';
export type {MosPlaybackState} from '@/Utils/mosPlaybackSnapshot';

interface PlaybackTimer {
    objectKey: string
    deadline: number
    generation: number
    timeout: number | null
}

interface ExecutionResult {
    status?: string
    sectionId?: string | null
    onAir?: boolean
    error?: string | null
    automaticDurationSeconds?: number
    remainingDurationMs?: number
}

function automaticRemainingMs(execution: ExecutionResult): number | null {
    const {automaticDurationSeconds, remainingDurationMs} = execution;
    if (!Number.isFinite(automaticDurationSeconds) || (automaticDurationSeconds ?? 0) <= 0
        || !Number.isFinite(remainingDurationMs) || (remainingDurationMs ?? -1) < 0
        || (remainingDurationMs ?? Infinity) > (automaticDurationSeconds as number) * 1000) return null;
    return remainingDurationMs as number;
}

interface LBPortalConnection {endpoint: string; accessKey: string; timeoutMs?: number}

export function localizeLBPortalMessage(message: string): string {
    const missingParameters = message.match(/^Missing mapped parameter\(s\):\s*(.+)$/i);
    if (missingParameters) return `Lipsesc parametrii mapați: ${missingParameters[1]}`;

    const knownMessages: Record<string, string> = {
        'No saved MOS mapping matches this template.': 'Nu există o mapare MOS salvată pentru acest template.',
        'Plasma execution is disabled for standalone projects.': 'Trimiterea comenzilor Plasma este dezactivată pentru proiectele independente.',
        'Section needs operator resync.': 'Secțiunea necesită resincronizare din LB-Portal.',
        'LiveBoard operation queue is full.': 'Coada de comenzi LiveBoard este plină. Încearcă din nou în câteva momente.',
        'LiveBoard disconnected during execution.': 'Conexiunea cu LiveBoard s-a întrerupt în timpul executării comenzii.',
        'LiveBoard disconnected before auto-exit; operator resync required.': 'Conexiunea cu LiveBoard s-a întrerupt înainte de închiderea automată. Secțiunea necesită resincronizare.',
    };

    return knownMessages[message] || message;
}

export function createRequestId(): string {
    const cryptoApi = globalThis.crypto;
    if (typeof cryptoApi?.randomUUID === 'function') return cryptoApi.randomUUID();

    const bytes = new Uint8Array(16);
    if (typeof cryptoApi?.getRandomValues === 'function') cryptoApi.getRandomValues(bytes);
    else bytes.forEach((_, index) => { bytes[index] = Math.floor(Math.random() * 256); });
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, value => value.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function useLBPortalController() {
    const [connection, setConnection] = useState<LBPortalConnection | null>(null);
    const [status, setStatus] = useState<LBPortalStatus>('loading');
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState<string | null>(null);
    const [lastPlayedObjectKey, setLastPlayedObjectKey] = useState<string | null>(null);
    const [playbackStates, setPlaybackStates] = useState<Record<string, MosPlaybackState>>({});
    const playbackStatesRef = useRef(playbackStates);
    playbackStatesRef.current = playbackStates;
    const timersBySection = useRef<Record<string, PlaybackTimer>>({});
    const timerGeneration = useRef(0);
    const mounted = useRef(true);
    const requestsInFlight = useRef(0);
    const requestRevision = useRef(0);

    const clearSectionTimer = useCallback((sectionId: string | null | undefined) => {
        if (!sectionId) return;
        const timer = timersBySection.current[sectionId];
        if (!timer) return;
        if (timer.timeout !== null) window.clearTimeout(timer.timeout);
        delete timersBySection.current[sectionId];
    }, []);

    const clearInactiveSectionTimers = useCallback((snapshot: PlasmaPlaybackSnapshot) => {
        if (snapshot.identityVersion === 1) {
            for (const sectionId of Object.keys(timersBySection.current)) clearSectionTimer(sectionId);
            return;
        }
        for (const section of snapshot.sections) {
            if (!['ON_A', 'ON_B', 'ON_SINGLE'].includes(section.state)) clearSectionTimer(section.sectionId);
        }
    }, [clearSectionTimer]);

    const expireSectionTimer = useCallback((sectionId: string, generation: number) => {
        const timer = timersBySection.current[sectionId];
        if (!mounted.current || !timer || timer.generation !== generation) return;
        const remaining = timer.deadline - Date.now();
        if (remaining > 0) {
            timer.timeout = window.setTimeout(() => expireSectionTimer(sectionId, generation), remaining);
            return;
        }
        const objectKey = timer.objectKey;
        delete timersBySection.current[sectionId];
        setPlaybackStates(current => {
            if (!current[objectKey]?.onAir || current[objectKey]?.sectionId !== sectionId) return current;
            return {...current, [objectKey]: {...current[objectKey], onAir: false}};
        });
        setLastPlayedObjectKey(current => current === objectKey ? null : current);
    }, []);

    const scheduleSectionTimer = useCallback((sectionId: string, objectKey: string, remainingMs: number) => {
        clearSectionTimer(sectionId);
        const generation = ++timerGeneration.current;
        const timer: PlaybackTimer = {objectKey, deadline: Date.now() + remainingMs, generation, timeout: null};
        timersBySection.current[sectionId] = timer;
        timer.timeout = window.setTimeout(() => expireSectionTimer(sectionId, generation), remainingMs);
    }, [clearSectionTimer, expireSectionTimer]);

    const updateNoopTimer = useCallback((sectionId: string, objectKey: string, remainingMs: number | null) => {
        const timer = timersBySection.current[sectionId];
        if (!timer) {
            if (remainingMs !== null) scheduleSectionTimer(sectionId, objectKey, remainingMs);
            return;
        }
        timer.objectKey = objectKey;
        if (remainingMs === null) return;
        const reportedDeadline = Date.now() + remainingMs;
        if (reportedDeadline >= timer.deadline) return;
        timer.deadline = reportedDeadline;
        if (timer.timeout !== null) window.clearTimeout(timer.timeout);
        timer.timeout = window.setTimeout(() => expireSectionTimer(sectionId, timer.generation), remainingMs);
    }, [expireSectionTimer, scheduleSectionTimer]);

    useEffect(() => {
        mounted.current = true;
        const catchUpExpiredTimers = () => {
            for (const [sectionId, timer] of Object.entries(timersBySection.current)) {
                if (timer.deadline <= Date.now()) expireSectionTimer(sectionId, timer.generation);
            }
        };
        if (typeof document !== 'undefined') document.addEventListener('visibilitychange', catchUpExpiredTimers);
        return () => {
            mounted.current = false;
            if (typeof document !== 'undefined') document.removeEventListener('visibilitychange', catchUpExpiredTimers);
            for (const timer of Object.values(timersBySection.current)) if (timer.timeout !== null) window.clearTimeout(timer.timeout);
            timersBySection.current = {};
        };
    }, [expireSectionTimer]);

    useEffect(() => {
        let disposed = false;
        fetch(route('lb-portal.connection'), {headers: {Accept: 'application/json'}, credentials: 'same-origin', cache: 'no-store'})
            .then(async response => {
                if (response.status === 422 || response.status === 404) return null;
                if (!response.ok) throw new Error('Setările LB-Portal nu au putut fi citite.');
                return await response.json() as LBPortalConnection;
            })
            .then(value => {
                if (disposed) return;
                if (!value?.endpoint || !value.accessKey) { setStatus('unconfigured'); return; }
                setConnection(value);
                setStatus('ready');
            })
            .catch(() => { if (!disposed) setStatus('error'); });
        return () => { disposed = true; };
    }, []);

    useEffect(() => {
        if (!connection || status !== 'ready') return;
        let disposed = false;
        let polling = false;
        let pending: AbortController | null = null;
        const poll = async () => {
            if (disposed || polling || requestsInFlight.current) return;
            const revision = requestRevision.current;
            polling = true;
            const abort = new AbortController();
            pending = abort;
            const timeout = window.setTimeout(() => abort.abort(), connection.timeoutMs ?? 5000);
            try {
                const response = await fetch(`${connection.endpoint}/v1/playback-state`, {
                    headers: {Authorization: `Bearer ${connection.accessKey}`}, cache: 'no-store', signal: abort.signal,
                });
                if (!response.ok) throw new Error('Playback state unavailable.');
                const data = await response.json() as {playback?: unknown};
                if (disposed || requestsInFlight.current || revision !== requestRevision.current) return;
                if (!isPlaybackSnapshot(data.playback)) throw new Error('Invalid playback state.');
                if (data.playback.busy) return;
                const snapshot = data.playback;
                clearInactiveSectionTimers(snapshot);
                setPlaybackStates(current => reconcileMosPlayback(current, snapshot));
                setLastPlayedObjectKey(current => current && playbackStatesRef.current[current]
                    && !reconcileMosPlayback({[current]: playbackStatesRef.current[current]}, snapshot)[current]?.onAir ? null : current);
            } catch {
                if (!disposed && !requestsInFlight.current && revision === requestRevision.current) {
                    setPlaybackStates(current => Object.fromEntries(Object.entries(current).filter(([key]) => !key.startsWith('mos-source:'))));
                    setLastPlayedObjectKey(current => current?.startsWith('mos-source:') ? null : current);
                }
            } finally { window.clearTimeout(timeout); pending = null; polling = false; }
        };
        void poll();
        const interval = window.setInterval(() => void poll(), 1500);
        return () => { disposed = true; pending?.abort(); window.clearInterval(interval); };
    }, [connection, status, clearInactiveSectionTimers]);

    const sendPlay = useCallback(async (object: MosObject, action: MosPlaybackAction = 'PLAY', source?: PlasmaMosSourceIdentity): Promise<boolean> => {
        if (!connection || status !== 'ready') {
            setMessage(`Configurează conexiunea LB-Portal în Setări înainte de ${action}.`);
            return false;
        }
        const hasTextValues = object.editableObjects.some(field => field.value.trim() !== '');
        const params = hasTextValues ? Object.fromEntries(object.editableObjects.map(field => [field.name, field.value])) : undefined;
        const requestId = createRequestId();
        const payload = {
            requestId,
            source: 'plasma.test',
            type: action === 'PLAY' ? 'mos-play' : 'mos-resume',
            template: object.slug,
            ...(source ? {plasmaMosSource: source} : {}),
            ...(action === 'PLAY' && params ? {params} : {}),
        };
        setBusy(true);
        setMessage(null);
        requestsInFlight.current++;
        requestRevision.current++;
        try {
            const abortController = new AbortController();
            const timeout = window.setTimeout(() => abortController.abort(), connection.timeoutMs ?? 5000);
            let response: Response;
            try {
                response = await fetch(`${connection.endpoint}/v1/requests`, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', Authorization: `Bearer ${connection.accessKey}`},
                    body: JSON.stringify(payload),
                    cache: 'no-store',
                    signal: abortController.signal,
                });
            } finally { window.clearTimeout(timeout); }
            const result = await response.json().catch(() => ({})) as {requestId?: string; error?: string; execution?: ExecutionResult; playback?: unknown};
            if (!response.ok || result.requestId !== requestId) throw new Error(result.error || `LB-Portal a răspuns cu HTTP ${response.status}.`);
            if (!mounted.current) return false;
            const objectKey = source ? mosPlaybackKey(source) : object.objectKey || object.commandId;
            if (!result.execution || !['completed', 'noop'].includes(result.execution.status || '')) throw new Error(result.execution?.error || result.error || 'LB-Portal nu a confirmat starea graficii de la LiveBoard.');
            const snapshot = isPlaybackSnapshot(result.playback) ? result.playback : null;
            if (snapshot) clearInactiveSectionTimers(snapshot);
            if (action === 'PLAY' && result.execution.onAir) {
                const sectionId = result.execution.sectionId ?? null;
                const automaticMs = automaticRemainingMs(result.execution);
                if (sectionId) {
                    if (snapshot?.identityVersion === 1) clearSectionTimer(sectionId);
                    else if (result.execution.status === 'noop') updateNoopTimer(sectionId, objectKey, automaticMs);
                    else if (automaticMs === null) clearSectionTimer(sectionId);
                    else scheduleSectionTimer(sectionId, objectKey, automaticMs);
                }
                const expiredImmediately = automaticMs === 0;
                if (expiredImmediately && sectionId) clearSectionTimer(sectionId);
                setPlaybackStates(current => {
                    const next = {...current};
                    if (sectionId) for (const [key, state] of Object.entries(next)) if (state.sectionId === sectionId) next[key] = {...state, onAir: false};
                    next[objectKey] = {onAir: !expiredImmediately, sectionId,
                        ...(source ? {template: object.slug} : {}),
                        ...(snapshot?.requestInstanceId ? {instanceId: snapshot.requestInstanceId, sessionId: snapshot.sessionId} : {})};
                    return snapshot ? reconcileMosPlayback(next, snapshot) : next;
                });
                setLastPlayedObjectKey(current => expiredImmediately
                    ? current === objectKey ? null : current
                    : objectKey);
            } else if (action === 'RESUME' && result.execution.onAir === false) {
                const sectionId = result.execution.sectionId ?? playbackStates[objectKey]?.sectionId ?? null;
                clearSectionTimer(sectionId);
                setPlaybackStates(current => {
                    const next = {...current, [objectKey]: {onAir: false, sectionId}};
                    return snapshot ? reconcileMosPlayback(next, snapshot) : next;
                });
                setLastPlayedObjectKey(current => current === objectKey ? null : current);
            } else {
                throw new Error('LiveBoard nu a confirmat schimbarea stării graficii.');
            }
            setMessage(null);
            return true;
        } catch (error) {
            if (!mounted.current) return false;
            setMessage(error instanceof Error && error.name === 'AbortError'
                ? 'LB-Portal nu a răspuns în 5 secunde. Verifică aplicația, IP-ul și portul.'
                : error instanceof Error ? localizeLBPortalMessage(error.message) : 'Cererea către LB-Portal a eșuat.');
            return false;
        } finally { requestsInFlight.current--; if (mounted.current) setBusy(false); }
    }, [clearInactiveSectionTimers, clearSectionTimer, connection, expireSectionTimer, playbackStates, scheduleSectionTimer, status, updateNoopTimer]);

    return {status, busy, message, lastPlayedObjectKey, playbackStates, sendPlay};
}
