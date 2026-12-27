import type {MosObject} from '@/types';

interface Word {value: string; start: number; end: number}
export interface TextRange {start: number; end: number}

function words(text: string): Word[] {
    return Array.from(text.matchAll(/[\p{L}\p{N}][\p{L}\p{M}\p{N}]*/gu), match => ({
        value: match[0].normalize('NFD').replace(/\p{M}/gu, '').toLocaleLowerCase('ro'),
        start: match.index!,
        end: match.index! + match[0].length,
    }));
}

/** Locate the displayed MOS values while retaining offsets in the original text. */
export function mosTextRanges(text: string, objects: MosObject[]): TextRange[] {
    const tokens = words(text);
    const phrases = new Map<string, string[]>();
    for (const object of objects) {
        const values = (object.editableObjects ?? []).map(field => field.value?.trim() ?? '').filter(Boolean);
        for (const value of [...values, values.join(' ')]) {
            const parts = words(value).map(word => word.value);
            // Very short and numeric fields are too ambiguous to highlight reliably.
            if (!parts.length || !parts.some(part => /\p{L}/u.test(part)) || parts.join('').length < 4) continue;
            phrases.set(parts.join(' '), parts);
        }
    }
    const ranges: TextRange[] = [];
    for (const parts of phrases.values()) {
        for (let index = 0; index <= tokens.length - parts.length; index++) {
            if (parts.every((part, offset) => tokens[index + offset].value === part)) {
                ranges.push({start: tokens[index].start, end: tokens[index + parts.length - 1].end});
            }
        }
    }
    ranges.sort((a, b) => a.start - b.start || b.end - a.end);
    const merged: TextRange[] = [];
    for (const range of ranges) {
        const previous = merged[merged.length - 1];
        if (previous && range.start < previous.end) previous.end = Math.max(previous.end, range.end);
        else merged.push({...range});
    }
    return merged;
}
