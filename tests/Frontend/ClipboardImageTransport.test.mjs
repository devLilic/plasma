import assert from 'node:assert/strict';
import {test} from 'node:test';
import {fileURLToPath} from 'node:url';
import {createServer} from 'vite';

test('clipboard crop sends a multipart file and crop fields', async () => {
    const server = await createServer({
        configFile: false,
        resolve: {alias: {'@': fileURLToPath(new URL('../../resources/js', import.meta.url))}},
        server: {middlewareMode: true},
        appType: 'custom',
    });
    try {
        const {API} = await server.ssrLoadModule('/resources/js/API/API.ts');
        const {externalImagesApi} = await server.ssrLoadModule('/resources/js/API/externalImages.api.ts');
        API.defaults.adapter = async config => {
            assert.equal(config.url, '/crop/clipboard');
            assert.ok(config.data instanceof FormData);
            assert.equal(config.data.get('data[image]').type, 'image/png');
            assert.equal(config.data.get('data[section][width]'), '80');
            assert.equal(config.data.get('data[article_id]'), '42');
            const request = new Request('https://example.test/crop/clipboard', {method: 'POST', body: config.data});
            assert.match(request.headers.get('content-type'), /^multipart\/form-data; boundary=/);
            const body = await request.formData();
            assert.equal(await body.get('data[image]').text(), 'image bytes');
            return {data: {id: 1}, status: 201, statusText: 'Created', headers: {}, config};
        };
        const result = await externalImagesApi.cropClipboard(new Blob(['image bytes'], {type: 'image/png'}),
            {unit: '%', x: 0, y: 0, width: 80, height: 45}, 'test', 42);
        assert.equal(result.id, 1);
    } finally {
        await server.close();
    }
});
