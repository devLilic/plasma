import {createAsyncThunk, createSlice, PayloadAction} from '@reduxjs/toolkit';
import {CropImageWithTagsQuery, SelectedExternalImage} from '@/types';
import {externalImagesApi} from '@/API/externalImages.api';
import {articlesActions} from '@/Store/article/article.slice';
import {imagesActions} from '@/Store/image/image.slice';
import {PercentCrop} from 'react-image-crop';

interface ExternalImageState {
    loading: boolean;
    error: string | null;
    selected: SelectedExternalImage;
}

const emptySelection: SelectedExternalImage = {
    url: '',
    readyToCrop: false,
    croppedUrl: null,
    cropSection: {
        crop: {unit: 'px', x: 0, y: 0, width: 0, height: 0},
        percentCrop: {unit: '%', x: 0, y: 0, width: 0, height: 0},
    },
};

const initialState: ExternalImageState = {loading: false, error: null, selected: emptySelection};

const externalImageSlice = createSlice({
    name: 'externalImages',
    initialState,
    reducers: {
        resetCrop: state => {
            state.selected = emptySelection;
            state.error = null;
        },
        setExternalUrlLink: (state, action: PayloadAction<string>) => {
            state.selected.url = action.payload;
            state.error = null;
        },
    },
    extraReducers: builder => builder
        .addCase(cropExternalImage.pending, state => {
            state.loading = true;
            state.error = null;
        })
        .addCase(cropExternalImage.fulfilled, state => {
            state.loading = false;
            state.selected = emptySelection;
        })
        .addCase(cropExternalImage.rejected, (state, action) => {
            state.loading = false;
            state.error = (action.payload as string) ?? 'Imaginea nu a putut fi salvată.';
        })
        .addCase(cropClipboardImage.pending, state => {
            state.loading = true;
            state.error = null;
        })
        .addCase(cropClipboardImage.fulfilled, state => {
            state.loading = false;
            state.selected = emptySelection;
        })
        .addCase(cropClipboardImage.rejected, (state, action) => {
            state.loading = false;
            state.error = (action.payload as string) ?? 'Imaginea nu a putut fi salvată.';
        }),
});

export const externalImagesReducer = externalImageSlice.reducer;
export const externalImagesActions = externalImageSlice.actions;

export const cropExternalImage = createAsyncThunk(
    'externalImages/cropExternalImage',
    async (query: CropImageWithTagsQuery, {dispatch, rejectWithValue}) => {
        try {
            const image = await externalImagesApi.crop(query);
            dispatch(articlesActions.setLocalBackgroundImage({articleId: query.article_id, image}));
            dispatch(imagesActions.upsertImage(image));
            return image;
        } catch (error: any) {
            const response = error?.response?.data;
            const validationMessage = response?.errors?.['data.url']?.[0]
                ?? response?.errors?.['data.section']?.[0];
            return rejectWithValue(validationMessage ?? response?.message ?? 'Imaginea nu a putut fi salvată.');
        }
    },
);

export const cropClipboardImage = createAsyncThunk(
    'externalImages/cropClipboardImage',
    async (query: {file: Blob; section: PercentCrop; tags: string; articleId: number}, {dispatch, rejectWithValue}) => {
        try {
            const image = await externalImagesApi.cropClipboard(query.file, query.section, query.tags, query.articleId);
            dispatch(articlesActions.setLocalBackgroundImage({articleId: query.articleId, image}));
            dispatch(imagesActions.upsertImage(image));
            return image;
        } catch (error: any) {
            const response = error?.response?.data;
            return rejectWithValue(response?.errors?.['data.image']?.[0] ?? response?.errors?.['data.section']?.[0] ?? response?.message ?? 'Imaginea nu a putut fi salvată.');
        }
    },
);
