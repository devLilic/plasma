import {
    createAsyncThunk,
    createEntityAdapter,
    createSlice, PayloadAction,
} from "@reduxjs/toolkit";
import {Image} from "@/types";
import {TypeRootState} from "@/Store/store";
import {imagesApi} from "@/API/images.api";

const imagesAdapter = createEntityAdapter<Image>()

const initialState = imagesAdapter.getInitialState({
    loading: false,
    error: '',
    requestId: ''
})

export const imagesSlice = createSlice({
    name: "images",
    initialState,
    reducers: {
        setImages: (state, action: PayloadAction<Image[]>) => {
            imagesAdapter.setAll(state, action.payload)
        },
        upsertImage: (state, action: PayloadAction<Image>) => {
            imagesAdapter.upsertOne(state, action.payload)
        },
    },

    extraReducers: builder => {
        builder
            .addCase(fetchImages.pending, (state, action) => {
                state.loading = true
                state.error = ''
                state.requestId = action.meta.requestId
            })
            .addCase(fetchImages.fulfilled, (state, action) => {
                if (state.requestId !== action.meta.requestId) return
                state.loading = false
                imagesAdapter.setAll(state, action.payload)
            })
            .addCase(fetchImages.rejected, (state, action) => {
                if (state.requestId !== action.meta.requestId) return
                state.loading = false
                state.error = 'Imaginile nu au putut fi încărcate.'
            })
            .addCase(searchImages.pending, (state, action) => {
                state.loading = true
                state.error = ''
                state.requestId = action.meta.requestId
            })
            .addCase(searchImages.fulfilled, (state, action) => {
                if (state.requestId !== action.meta.requestId) return
                state.loading = false
                imagesAdapter.setAll(state, action.payload)
            })
            .addCase(searchImages.rejected, (state, action) => {
                if (state.requestId !== action.meta.requestId) return
                state.loading = false
                state.error = 'Căutarea imaginilor a eșuat.'
            })
            .addCase(removeImage.fulfilled, (state, action: PayloadAction<{ id: number }>) => {
                imagesAdapter.removeOne(state, action.payload.id)
            })
            .addCase(updateImage.fulfilled, (state, action) => {
                imagesAdapter.upsertOne(state, action.payload)
            })
    }
})

export const fetchImages = createAsyncThunk(
    'images/fetchImages',
    async (query: {limit?: number, articleId?: number} | undefined, {rejectWithValue}) => {
        try {
            return await imagesApi.fetch(query)
        } catch (error) {
            return rejectWithValue(error)
        }
    })

export const searchImages = createAsyncThunk(
    'images/searchImages',
    async (query: {query: string, articleId?: number}) => {
        return await imagesApi.search(query.query, query.articleId)
    }
)

export const removeImage = createAsyncThunk(
    'images/removeImage',
    async (id: number) => {
        return await imagesApi.delete(id)
    }
)

export const updateImage = createAsyncThunk(
    'images/updateImage',
    async (query: { id: number, tags?: string, section?: import('react-image-crop').PercentCrop }, {rejectWithValue}) => {
        try {
            return await imagesApi.update(query.id, query.tags, query.section)
        } catch (error: any) {
            return rejectWithValue(error?.response?.data?.message ?? 'Imaginea nu a putut fi actualizată.')
        }
    }
)

export const {
    selectIds: selectImagesIds,
    selectAll: selectAllImages,
    selectById: selectImageById,
} = imagesAdapter.getSelectors<TypeRootState>(state => state.images)
export const imagesReducer = imagesSlice.reducer
export const imagesActions = imagesSlice.actions
