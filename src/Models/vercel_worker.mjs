import { Console } from 'node:console';
import { once } from 'node:events';
import { createInterface } from 'node:readline';
import { pathToFileURL } from 'node:url';

const output = process.stdout;
globalThis.console = new Console(process.stderr, process.stderr);
const controller = new AbortController();
process.stdin.once('end', () => controller.abort());
const lines = createInterface({ input: process.stdin, crlfDelay: Infinity });

const networkErrors = new Set([
  'failed to fetch',
  'network error',
  'fetch failed',
  'networkerror when attempting to fetch resource',
  'load failed',
  'network request failed',
  'the internet connection appears to be offline',
]);

function failure(error) {
  const message = error instanceof Error ? error.message : String(error);
  if (error?.[Symbol.for('vercel.ai.error.AI_APICallError')] === true) {
    return { message, statusCode: error.statusCode, responseBody: error.responseBody, isRetryable: error.isRetryable };
  }
  return {
    message,
    networkError: error instanceof TypeError && networkErrors.has(message.toLowerCase().replace(/\.$/, '')),
  };
}

async function emit(frame) {
  await new Promise((resolve, reject) => {
    output.write(`${JSON.stringify(frame)}\n`, (error) => error ? reject(error) : resolve());
  });
}

try {
  const [line] = await once(lines, 'line');
  const request = JSON.parse(line);
  const { options } = request;
  const imported = await import(pathToFileURL(request.module).href);
  const model = imported[request.exportName];
  if (model?.specificationVersion !== 'v3' || typeof model.doStream !== 'function') {
    throw new TypeError('The configured module must export a LanguageModelV3 instance.');
  }
  if (model.modelId !== request.modelId || model.provider !== request.provider) {
    throw new Error(`The module exports ${model.provider}/${model.modelId}. Use those identifiers for the Node provider.`);
  }
  for (const message of options.prompt ?? []) {
    if (!Array.isArray(message.content)) continue;
    for (const part of message.content) {
      if (part.type !== 'file') continue;
      part.data = typeof part.data === 'string'
        ? new Uint8Array(Buffer.from(part.data, 'base64'))
        : new URL(part.data.url);
    }
  }
  const { stream } = await model.doStream({ ...options, abortSignal: controller.signal });
  const reader = stream.getReader();
  const cancel = () => { reader.cancel(controller.signal.reason).catch(() => {}); };
  controller.signal.addEventListener('abort', cancel, { once: true });
  try {
    if (controller.signal.aborted) cancel();
    while (!controller.signal.aborted) {
      const { value, done } = await reader.read();
      if (done || controller.signal.aborted) break;
      if (value.type === 'raw') continue;
      const part = value.type === 'error' && value.error instanceof Error
        ? { ...value, error: failure(value.error) }
        : value;
      await emit({ part });
    }
    if (!controller.signal.aborted) await emit({ done: true });
  } finally {
    controller.signal.removeEventListener('abort', cancel);
    reader.releaseLock();
  }
} catch (error) {
  if (!controller.signal.aborted) await emit({ failure: failure(error) });
} finally {
  lines.close();
  process.stdin.destroy();
}
