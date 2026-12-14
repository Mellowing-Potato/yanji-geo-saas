(() => {
  'use strict';

  const profilePath = (value) => typeof value === 'string' && /^\/people\/[^/?#\s]+$/.test(value) ? value : null;

  globalThis.YANJI_ADAPTERS.mountBridge({
    platform: 'zhihu',
    channel: 'yanji-zhihu-draft',
    startMessageType: 'REQUEST',
    workerStartType: 'YANJI_START_DRAFT',
    resultRuntimeType: 'YANJI_DRAFT_RESULT',
    sendAck: true,
    errorCode: 'extension_error',
    validateStartPayload(payload) {
      return typeof payload?.title === 'string' && !!payload.title.trim() && payload.title.length <= 100
        && typeof payload?.body === 'string' && !!payload.body.trim() && payload.body.length <= 60000
        && typeof payload?.profileUrl === 'string';
    },
    formatResult(message, receipt) {
      const result = message.result || {};
      return receipt({
        ok: !!result.ok,
        code: result.code || (result.ok ? 'draft_saved' : 'extension_error'),
        expectedProfile: profilePath(result.expectedProfile),
        currentProfile: profilePath(result.currentProfile),
        identityStage: ['profile_changing', 'profile_menu_unavailable'].includes(result.identityStage)
          ? result.identityStage : null,
        saveStage: ['platform_not_saved', 'transition_not_observed'].includes(result.saveStage)
          ? result.saveStage : null,
        saved: !!result.saved,
        draftUrl: result.draftUrl || null,
        imagePolicy: result.imagePolicy || 'manual_placeholder',
        imageCount: Number.isInteger(result.imageCount) ? result.imageCount : 0,
        manualImages: Number.isInteger(result.manualImages) ? result.manualImages : 0,
        transferredImages: Number.isInteger(result.transferredImages) ? result.transferredImages : 0,
      });
    },
  });
})();
