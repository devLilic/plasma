export interface PlasmaMosSourceIdentity {playlistId: string; groupId: string; itemId: string}

export interface PlasmaPlaybackSnapshot {
    sessionId: string;
    busy: boolean;
    requestInstanceId: string | null;
    identityVersion?: 1;
    sections: Array<{sectionId: string; state: string; instanceId: string | null; plasmaMosSource?: PlasmaMosSourceIdentity | null; sourceTemplate?: string | null}>;
}

export interface MosPlaybackState {
    onAir: boolean;
    sectionId: string | null;
    instanceId?: string;
    sessionId?: string;
    template?: string;
}

export function mosPlaybackKey(source: PlasmaMosSourceIdentity): string {
    return `mos-source:${JSON.stringify([source.playlistId, source.groupId, source.itemId])}`;
}

export function mosPlaybackSourceForRow(article: {id: number; playlist_id: number; mos_playback_ids?: Record<string, string>} | null, rowKey: string): PlasmaMosSourceIdentity | undefined {
    const itemId = article?.mos_playback_ids?.[rowKey];
    return article?.playlist_id && itemId ? {playlistId: String(article.playlist_id), groupId: String(article.id), itemId} : undefined;
}

function isSource(value: unknown): value is PlasmaMosSourceIdentity {
    if (!value || typeof value !== 'object') return false;
    const source = value as PlasmaMosSourceIdentity;
    return [source.playlistId, source.groupId, source.itemId].every(id => typeof id === 'string' && id.length > 0 && id.length <= 300 && !/[\x00-\x1f\x7f]/.test(id));
}

export function isPlaybackSnapshot(value: unknown): value is PlasmaPlaybackSnapshot {
    if (!value || typeof value !== 'object') return false;
    const snapshot = value as PlasmaPlaybackSnapshot;
    return typeof snapshot.sessionId === 'string' && typeof snapshot.busy === 'boolean'
        && (snapshot.requestInstanceId === null || typeof snapshot.requestInstanceId === 'string')
        && Array.isArray(snapshot.sections) && snapshot.sections.every(section => section
            && typeof section.sectionId === 'string' && typeof section.state === 'string'
            && (section.instanceId === null || typeof section.instanceId === 'string')
            && (section.plasmaMosSource == null || isSource(section.plasmaMosSource))
            && (section.sourceTemplate == null || typeof section.sourceTemplate === 'string'));
}

/** Reconcile legacy instances and the source identities confirmed by LB-Portal. */
export function reconcileMosPlayback(current: Record<string, MosPlaybackState>, snapshot: PlasmaPlaybackSnapshot): Record<string, MosPlaybackState> {
    let next = current;
    for (const [key, state] of Object.entries(current)) {
        if (snapshot.identityVersion === 1 && key.startsWith('mos-source:')) {
            if (next === current) next = {...current};
            delete next[key];
            continue;
        }
        if (!state.instanceId || !state.sessionId) continue;
        const section = snapshot.sections.find(item => item.sectionId === state.sectionId);
        const matches = state.sessionId === snapshot.sessionId && section?.instanceId === state.instanceId;
        const onAir = !!matches && ['ON_A', 'ON_B', 'ON_SINGLE'].includes(section!.state);
        const updated: MosPlaybackState = matches ? {...state, onAir} : {onAir: false, sectionId: state.sectionId};
        if (state.onAir !== updated.onAir || state.instanceId !== updated.instanceId || state.sessionId !== updated.sessionId) {
            if (next === current) next = {...current};
            next[key] = updated;
        }
    }
    if (snapshot.identityVersion === 1) {
        for (const section of snapshot.sections) {
            if (!['ON_A', 'ON_B', 'ON_SINGLE'].includes(section.state) || !section.plasmaMosSource || !section.sourceTemplate) continue;
            if (next === current) next = {...current};
            next[mosPlaybackKey(section.plasmaMosSource)] = {onAir: true, sectionId: section.sectionId, template: section.sourceTemplate,
                ...(section.instanceId ? {instanceId: section.instanceId, sessionId: snapshot.sessionId} : {})};
        }
    }
    const keys = Object.keys(next);
    if (keys.length === Object.keys(current).length && keys.every(key => {
        const a = next[key], b = current[key];
        return !!b && a.onAir === b.onAir && a.sectionId === b.sectionId && a.instanceId === b.instanceId
            && a.sessionId === b.sessionId && a.template === b.template;
    })) return current;
    return next;
}
