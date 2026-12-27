import React, {useEffect, useMemo, useState} from 'react';
import {createPortal} from 'react-dom';
import {PhotoIcon} from '@heroicons/react/24/outline';
import ImageItem from '@/Components/LocalImages/ImageItem';
import TagsList from '@/Components/LocalImages/TagsList';
import {useTypedSelector} from '@/Hooks/useTypedSelector';
import {selectAllImages} from '@/Store/image/image.slice';
import {selectArticleById} from '@/Store/article/article.slice';
import {rankImagesForArticle} from '@/Utils/imageRelevance';
import {Article} from '@/types';

interface ImagesListProps {
    article?: Article
    articleId?: number
    preserveOrder?: boolean
    compact?: boolean
    onImageSelected: () => void
}

const ImagesList = ({article: suppliedArticle, articleId, preserveOrder = false, compact = false, onImageSelected}: ImagesListProps) => {
    const images = useTypedSelector(selectAllImages);
    const selectedArticle = useTypedSelector(state => selectArticleById(state, state.articles.current));
    const article = suppliedArticle ?? selectedArticle;
    const rankedImages = useMemo(() => preserveOrder ? images : rankImagesForArticle(images, article), [images, article, preserveOrder]);
    const [preview, setPreview] = useState<{id: number; left: number; top: number} | null>(null);
    const previewImage = preview ? rankedImages.find(image => image.id === preview.id) : null;
    useEffect(() => {
        if (!preview) return;
        const close = () => setPreview(null);
        window.addEventListener('scroll', close, true);
        window.addEventListener('resize', close);
        window.addEventListener('keydown', close);
        return () => {window.removeEventListener('scroll', close, true); window.removeEventListener('resize', close); window.removeEventListener('keydown', close);};
    }, [preview]);
    const showPreview = (id: number, element: HTMLElement) => {
        if (!compact) return;
        const rect = element.getBoundingClientRect();
        const width = Math.min(320, window.innerWidth - 16);
        const height = 250;
        const right = rect.right + 8;
        const left = right + width <= window.innerWidth - 8 ? right : rect.left - width - 8 >= 8 ? rect.left - width - 8 : Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
        const top = Math.max(8, Math.min(rect.top, window.innerHeight - height - 8));
        setPreview({id, left, top});
    };
    const endPreview = (id: number) => setPreview(current => current?.id === id ? null : current);
    if (!rankedImages.length) {
        return (
            <div className="flex min-h-64 flex-col items-center justify-center text-center">
                <PhotoIcon className="mb-3 h-10 w-10 text-[#c7c7cc]"/>
                <p className="font-semibold text-[#1c1c1e]">Nicio imagine găsită</p>
                <p className="mt-1 text-sm text-[#8e8e93]">Încearcă o altă etichetă sau încarcă o imagine nouă.</p>
            </div>
        );
    }
    return <><div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5">{rankedImages.map(image => <ImageItem key={image.id} imageId={image.id} articleId={articleId ?? article?.id ?? 0} compact={compact} onPreview={compact ? showPreview : undefined} onPreviewEnd={endPreview} onImageSelected={onImageSelected}/>)}</div>
        {compact && preview && previewImage && createPortal(<div className="prepare-library-preview" style={{left: preview.left, top: preview.top}} aria-hidden="true">
            <img src={previewImage.url || previewImage.thumbnailUrl} alt=""/>
            {previewImage.tags?.length > 0 && <div><TagsList tags={previewImage.tags} maxVisible={20}/></div>}
        </div>, document.body)}
    </>;
};

export default ImagesList;
