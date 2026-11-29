import { writeFileSync } from 'node:fs';

export const provider = {
  specificationVersion: 'v3',
  modelId: 'fixture',
  provider: 'test.chat',
  async doStream(options) {
    const mode = options.headers?.['test-mode'];
    if (mode === 'throttle' || mode === 'overflow') {
      const err = new Error('Call rejected');
      err[Symbol.for('vercel.ai.error.AI_APICallError')] = true;
      err.statusCode = mode === 'throttle' ? 429 : 400;
      err.responseBody = mode === 'overflow' ? '{"error":"context length exceeded"}' : '';
      throw err;
    }
    if (mode === 'network') throw new TypeError('fetch failed');

    console.log('A provider log message should not become a stream frame.');
    const { abortSignal } = options;
    return {
      stream: new ReadableStream({
        start(controller) {
          const files = options.prompt.flatMap((message) => Array.isArray(message.content) ? message.content : [])
            .filter((part) => part.type === 'file');
          const text = files.map((file) => {
            if (file.data instanceof URL) return file.data.host;
            if (file.data instanceof Uint8Array) return [...file.data].join(',');
            throw new TypeError('Expected a URL or Uint8Array');
          }).join(' ');
          controller.enqueue({ type: 'stream-start', warnings: [] });
          controller.enqueue({ type: 'text-start', id: 'answer' });
          controller.enqueue({ type: 'text-delta', id: 'answer', delta: text || 'streaming' });
          if (mode === 'cancel') {
            abortSignal.addEventListener('abort', () => writeFileSync(options.headers['test-marker'], 'aborted'));
            return;
          }
          if (mode === 'reader-error') return;
          controller.enqueue({ type: 'text-end', id: 'answer' });
          controller.enqueue({ type: 'finish', finishReason: { unified: 'stop' }, usage: { inputTokens: { total: 2 }, outputTokens: { total: 1 } } });
          controller.close();
        },
        pull(controller) {
          if (mode === 'reader-error') controller.error(new TypeError('fetch failed'));
        },
      }),
    };
  },
};
