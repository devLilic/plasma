import React, {useEffect, useLayoutEffect, useRef, useState} from 'react';
import ReactCrop, {PercentCrop, PixelCrop} from 'react-image-crop';
import {ArrowPathIcon} from '@heroicons/react/24/outline';
import 'react-image-crop/dist/ReactCrop.css';

interface CropBlockProps {
    url: string;
    handlePercentCropChange: (percentCrop: PercentCrop) => void;
    handleImageDimensionsChange?: (dimensions: {width: number; height: number} | null) => void;
    handleImageLoadError?: () => void;
    maxHeight?: string;
    fitViewport?: boolean;
}

const defaultPercentCrop: PercentCrop = {unit: '%', x: 0, y: 0, width: 0, height: 0};

export default function CropBlock({url, handlePercentCropChange, handleImageDimensionsChange, handleImageLoadError, maxHeight = 'min(52dvh, 520px)', fitViewport = false}: CropBlockProps) {
    const [crop, setCrop] = useState<PercentCrop>(defaultPercentCrop);
    const [loading, setLoading] = useState(true);
    const [availableHeight, setAvailableHeight] = useState<number | null>(null);
    const containerRef = useRef<HTMLDivElement>(null);
    const imageRef = useRef<HTMLImageElement>(null);
    const aspect = 16 / 9;

    useEffect(() => setLoading(true), [url]);

    useEffect(() => handleImageDimensionsChange?.(null), [url, handleImageDimensionsChange]);

    useLayoutEffect(() => {
        if (!fitViewport) return;
        const measure = () => {
            const top = containerRef.current?.getBoundingClientRect().top;
            if (top !== undefined) setAvailableHeight(Math.max(100, Math.min(520, window.innerHeight * 0.52, window.innerHeight - top - 32)));
        };
        const frame = window.requestAnimationFrame(measure);
        const observer = new ResizeObserver(measure);
        const workspace = containerRef.current?.closest('.prepare-workspace, .live-image-stage');
        if (workspace) observer.observe(workspace);
        window.addEventListener('resize', measure);
        return () => {window.cancelAnimationFrame(frame); observer.disconnect(); window.removeEventListener('resize', measure);};
    }, [fitViewport, url]);

    const displayMaxHeight = fitViewport && availableHeight !== null ? `${availableHeight}px` : maxHeight;

    const handleImageLoad = () => {
        setLoading(false);
        if (!imageRef.current) return;
        handleImageDimensionsChange?.({width: imageRef.current.naturalWidth, height: imageRef.current.naturalHeight});
        let height = imageRef.current.clientHeight;
        let width = Math.floor(height * aspect);
        if (width > imageRef.current.clientWidth) {
            width = imageRef.current.clientWidth;
            height = Math.floor(width / aspect);
        }
        const initial = {...defaultPercentCrop, width: width / imageRef.current.clientWidth * 100, height: height / imageRef.current.clientHeight * 100};
        setCrop(initial);
        handlePercentCropChange(initial);
    };

    const handleCropChange = (nextCrop: PixelCrop, percentCrop: PercentCrop) => {
        const next = {...defaultPercentCrop, x: percentCrop.x, y: percentCrop.y, width: Math.min(100, Math.max(0, percentCrop.width)), height: Math.min(100, Math.max(0, percentCrop.height))};
        setCrop(next);
        handlePercentCropChange(next);
    };

    return (
        <div ref={containerRef} className={`relative flex w-full items-start justify-center overflow-hidden rounded-none ${fitViewport ? '' : 'min-h-48'}`} style={{maxHeight: displayMaxHeight}} aria-busy={loading}>
            {loading && <span className="image-loading-indicator" aria-hidden="true"><span className="image-loading-spinner"><ArrowPathIcon className="h-5 w-5 animate-spin"/></span></span>}
            <ReactCrop crop={crop} onChange={handleCropChange} onComplete={handleCropChange} aspect={aspect}>
                <img src={url} ref={imageRef} onLoad={handleImageLoad} onError={() => {setLoading(false); handleImageLoadError?.();}} className={loading ? 'invisible' : ''} style={{display: 'block', width: 'auto', height: 'auto', maxWidth: '100%', maxHeight: displayMaxHeight, objectFit: 'contain'}}/>
            </ReactCrop>
        </div>
    );
}
