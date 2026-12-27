import React, {KeyboardEvent, useEffect, useId, useLayoutEffect, useRef, useState} from 'react';
import {MagnifyingGlassIcon} from '@heroicons/react/24/outline';
import ImagesList from '@/Components/LocalImages/ImagesList';
import {useActions} from '@/Hooks/useActions';
import {useTypedSelector} from '@/Hooks/useTypedSelector';
import Loading from '@/Components/UI/Svg/Loading';
import {Article, Tag} from '@/types';
import {tagsApi} from '@/API/tags.api';

interface LocalTabProps {
    article: Article
    onImageSelected: () => void
    autoFocusSearch?: boolean
    compact?: boolean
}

const LocalTab = ({article, onImageSelected, autoFocusSearch = false, compact = false}: LocalTabProps) => {
    const [searchTag, setSearchTag] = useState('');
    const [suggestions, setSuggestions] = useState<Tag[]>([]);
    const [suggestionsOpen, setSuggestionsOpen] = useState(false);
    const [activeSuggestion, setActiveSuggestion] = useState(-1);
    const listId = useId();
    const searchRef = useRef<HTMLInputElement>(null);
    const resultsRef = useRef<HTMLDivElement>(null);
    const suggestionsRef = useRef<HTMLUListElement>(null);
    const [suggestionsAbove, setSuggestionsAbove] = useState(true);
    const loading = useTypedSelector(state => state.images.loading);
    const error = useTypedSelector(state => state.images.error);
    const {fetchImages, searchImages} = useActions();

    useEffect(() => {
        const timer = setTimeout(() => searchTag.trim().length > 1
            ? searchImages({query: searchTag.trim(), articleId: article.id})
            : fetchImages({limit: 100, articleId: article.id}), 250);
        return () => clearTimeout(timer);
    }, [searchTag, article.id]);

    useEffect(() => {
        if (autoFocusSearch) searchRef.current?.focus({preventScroll: true});
    }, [autoFocusSearch]);

    useLayoutEffect(() => {
        if (!compact) return;
        const resize = () => {
            const results = resultsRef.current;
            if (results) results.style.maxHeight = `${Math.max(0, Math.min(430, window.innerHeight - results.getBoundingClientRect().top - 16))}px`;
        };
        resize();
        const observer = new ResizeObserver(resize);
        observer.observe(document.documentElement);
        window.addEventListener('resize', resize);
        return () => {observer.disconnect(); window.removeEventListener('resize', resize);};
    }, [compact]);

    useLayoutEffect(() => {
        if (!compact || !suggestionsOpen || !suggestions.length) return;
        const position = () => {
            const input = searchRef.current?.getBoundingClientRect();
            const list = suggestionsRef.current;
            if (!input || !list) return;
            const needed = list.offsetHeight + 6;
            setSuggestionsAbove(input.top >= needed + 8 || input.top > window.innerHeight - input.bottom);
        };
        position();
        window.addEventListener('resize', position);
        window.addEventListener('scroll', position, true);
        return () => {window.removeEventListener('resize', position); window.removeEventListener('scroll', position, true);};
    }, [compact, suggestionsOpen, suggestions]);

    useEffect(() => {
        const query = searchTag.trim();
        let current = true;
        if (!suggestionsOpen || query.length < 3 || query.length > 80) return;

        const timer = window.setTimeout(async () => {
            try {
                const tags = await tagsApi.suggestions(query);
                if (current) setSuggestions(tags.slice(0, 6));
            } catch {
                if (current) setSuggestions([]);
            }
        }, 250);
        return () => {
            current = false;
            window.clearTimeout(timer);
        };
    }, [searchTag, suggestionsOpen]);

    const selectSuggestion = (tag: Tag) => {
        setSearchTag(tag.title);
        setSuggestionsOpen(false);
        setSuggestions([]);
        setActiveSuggestion(-1);
    };

    const handleSearchKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'Escape' && suggestionsOpen && suggestions.length) {
            event.preventDefault();
            event.stopPropagation();
            setSuggestionsOpen(false);
            setActiveSuggestion(-1);
        } else if (suggestionsOpen && suggestions.length && ['ArrowDown', 'ArrowUp'].includes(event.key)) {
            event.preventDefault();
            setActiveSuggestion(current => event.key === 'ArrowDown'
                ? (current + 1) % suggestions.length
                : (current <= 0 ? suggestions.length - 1 : current - 1));
        } else if (event.key === 'Enter' && suggestionsOpen && activeSuggestion >= 0 && suggestions[activeSuggestion]) {
            event.preventDefault();
            selectSuggestion(suggestions[activeSuggestion]);
        }
    };

    return (
        <div className={compact ? 'prepare-library' : undefined}>
            <div className={`relative mx-auto max-w-md ${compact ? 'mb-2' : 'mb-5'}`}>
                <MagnifyingGlassIcon className="pointer-events-none absolute left-3.5 top-3 h-5 w-5 text-[#7c899d]"/>
                <input ref={searchRef} className="ios-search" value={searchTag} maxLength={80}
                    role="combobox" aria-label="Caută după etichetă" aria-autocomplete="list"
                    aria-expanded={suggestionsOpen && suggestions.length > 0}
                    aria-controls={suggestionsOpen && suggestions.length ? listId : undefined}
                    aria-activedescendant={suggestionsOpen && activeSuggestion >= 0 ? `${listId}-${activeSuggestion}` : undefined}
                    onChange={event => {
                        setSearchTag(event.target.value);
                        setSuggestions([]);
                        setActiveSuggestion(-1);
                        setSuggestionsOpen(true);
                    }}
                    onFocus={() => setSuggestionsOpen(true)}
                    onBlur={() => {setSuggestionsOpen(false); setSuggestions([]); setActiveSuggestion(-1);}}
                    onKeyDown={handleSearchKeyDown} placeholder="Caută după etichetă"/>
                {suggestionsOpen && suggestions.length > 0 && (
                    <ul ref={suggestionsRef} id={listId} role="listbox" aria-label="Etichete sugerate" className={`absolute left-0 right-0 z-30 overflow-hidden rounded-[18px] border border-white/90 bg-[#f5faff] p-1.5 shadow-lg ${compact && suggestionsAbove ? 'bottom-[calc(100%+6px)]' : 'top-[calc(100%+6px)]'}`}>
                        {suggestions.map((tag, index) => (
                            <li id={`${listId}-${index}`} key={tag.id} role="option" aria-selected={index === activeSuggestion}
                                className={`cursor-pointer rounded-xl px-3 py-2 text-sm text-[#14213d] ${index === activeSuggestion ? 'bg-[#dceaff]' : 'hover:bg-[#e7f1ff]'}`}
                                onMouseDown={event => event.preventDefault()} onClick={() => selectSuggestion(tag)}>
                                {tag.title}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            <div ref={resultsRef} className="max-h-[430px] overflow-y-auto pr-1">
                {loading && <div className="flex min-h-60 items-center justify-center"><Loading/></div>}
                {!loading && error && <div role="alert" className="rounded-2xl bg-[#ff3b30]/10 px-4 py-8 text-center text-sm text-[#ff3b30]">{error}</div>}
                {!loading && !error && <ImagesList article={article} articleId={article.id} preserveOrder={searchTag.trim().length > 1} compact={compact} onImageSelected={onImageSelected}/>}
            </div>
        </div>
    );
};

export default LocalTab;
