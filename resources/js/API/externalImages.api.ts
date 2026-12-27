import {API, ApiRequest, responseBody} from "@/API/API";
import {CropImageWithTagsQuery, Image} from "@/types";
import {PercentCrop} from 'react-image-crop';


interface ExternalImagesApi {
    crop: (query: CropImageWithTagsQuery) => Promise<Image>
    cropClipboard: (file: Blob, section: PercentCrop, tags: string, articleId: number) => Promise<Image>
}

export const externalImagesApi: ExternalImagesApi = {
    crop: (cropData) => ApiRequest.post('/crop', {data: cropData}),
    cropClipboard: (file, section, tags, articleId) => {
        const form = new FormData();
        form.append('data[image]', file, 'clipboard-image');
        for (const key of ['x', 'y', 'width', 'height'] as const) form.append(`data[section][${key}]`, String(section[key]));
        form.append('data[tags]', tags);
        form.append('data[article_id]', String(articleId));
        return API.post('/crop/clipboard', form).then(responseBody);
    }
}
