import {useEffect, useState} from 'react';
import type {MosObject} from '@/types';
import {mosTextRanges} from '@/Utils/mosTextHighlights';

interface Segment {slug: string; text: string; source: 'basic' | 'rundown' | 'local'}

export default function LiveSourceText({articleId, mosObjects = []}: {articleId: number; mosObjects?: MosObject[]}) {
    const [segments, setSegments] = useState<Segment[] | null>(null);
    const [error, setError] = useState('');

    useEffect(() => {
        const controller = new AbortController();
        fetch(`/articles/${articleId}/enps-source-text`, {
            headers: {Accept: 'application/json'}, credentials: 'same-origin', signal: controller.signal,
        }).then(response => {
            if (!response.ok) throw new Error('Textul sursă nu este disponibil. Reîmprospătează playlistul.');
            return response.json();
        }).then(data => setSegments(data.segments)).catch(reason => {
            if (!controller.signal.aborted) setError(reason instanceof Error ? reason.message : 'Textul nu a putut fi încărcat.');
        });
        return () => controller.abort();
    }, [articleId]);

    return <section id="live-source-text" className="live-preview-card live-source-text" aria-label="Text integral">
        {error && <p role="alert">{error}</p>}
        {!segments && !error && <p role="status">Se încarcă textul…</p>}
        {segments?.map((segment, index) => <div key={index}>
            <p className="ios-eyebrow">{segment.slug}</p>
            {segment.source === 'rundown' && <p className="text-sm text-amber-700">Text din rundown; poate fi limitat. Refresh playlist poate recupera sursa completă.</p>}
            <p className="whitespace-pre-wrap break-words text-sm leading-6">{segment.text
                ? <HighlightedText text={segment.text} objects={mosObjects}/>
                : 'Fără text în sursă.'}</p>
        </div>)}
    </section>;
}

function HighlightedText({text, objects}: {text: string; objects: MosObject[]}) {
    const ranges = mosTextRanges(text, objects);
    let cursor = 0;
    const parts = ranges.map(({start, end}) => {
        const before = text.slice(cursor, start);
        cursor = end;
        return <span key={start}>{before}<mark className="rounded-sm bg-[#ffe066] px-0.5 text-[#172033]">{text.slice(start, end)}</mark></span>;
    });
    return <>{parts}{text.slice(cursor)}</>;
}
