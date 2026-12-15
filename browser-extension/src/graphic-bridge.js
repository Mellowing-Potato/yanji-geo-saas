/* Page bridges for the 5 first-batch graphic channels (PUB-02) mounted on shared YANJI_ADAPTERS. */
(() => {
  'use strict';

  const registry = globalThis.YANJI_GRAPHIC_PLATFORMS;
  if (!registry || !globalThis.YANJI_ADAPTERS) return;

  for (const spec of Object.values(registry.PLATFORMS)) {
    const keyUpper = spec.key.toUpperCase();
    globalThis.YANJI_ADAPTERS.mountBridge({
      platform: spec.key,
      channel: spec.channel,
      startMessageType: 'START',
      workerStartType: 'YANJI_GRAPHIC_START_' + keyUpper,
      resultRuntimeType: 'YANJI_GRAPHIC_RESULT_' + keyUpper,
      stageRuntimeType: 'YANJI_GRAPHIC_STAGE_' + keyUpper,
      sendAck: false,
      errorCode: 'helper_error',
      formatResult(message, receipt) {
        const result = message.result || {};
        return receipt({
          ok: !!result.ok,
          saved: !!result.saved && !!result.ok,
          code: result.code || 'helper_error',
          draftLabel: typeof result.draftLabel === 'string' ? result.draftLabel : null,
          imagePolicy: result.imagePolicy || 'transfer',
        });
      },
    });
  }
})();
