(() => {
  'use strict';

  globalThis.YANJI_ADAPTERS.mountBridge({
    platform: 'weibo',
    channel: 'yanji-weibo-draft',
    startMessageType: 'START',
    workerStartType: 'YANJI_WEIBO_START',
    resultRuntimeType: 'YANJI_WEIBO_RESULT',
    stageRuntimeType: 'YANJI_WEIBO_STAGE',
    sendAck: false,
    errorCode: 'helper_error',
    formatResult(message, receipt) {
      const result = message.result || {};
      return receipt({
        ok: !!result.ok,
        saved: !!result.ok,
        code: result.code || 'helper_error',
        draftId: result.draftId || null,
        imagePolicy: result.imagePolicy || 'transfer',
      });
    },
  });
})();
