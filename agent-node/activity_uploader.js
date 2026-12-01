const logger = require('./logger');
const { validateActivity } = require('./activity_helper');

/**
 * Parse Laravel 422 errors object (e.g. { "activities.1.window_title": ["..."] })
 * into an array of { index, reason }.
 */
function extractServerErrorsByIndex(errorData, batchLength) {
  const errors = errorData && typeof errorData === 'object' ? errorData.errors : null;
  if (!errors || typeof errors !== 'object') return [];

  const byIndex = new Map();
  for (const [key, messages] of Object.entries(errors)) {
    const match = key.match(/^activities\.(\d+)(?:\.|$)/);
    if (match) {
      const idx = parseInt(match[1], 10);
      if (idx >= 0 && idx < batchLength) {
        const msgText = Array.isArray(messages) ? messages.join(' ') : String(messages);
        const existing = byIndex.get(idx) || [];
        existing.push(msgText);
        byIndex.set(idx, existing);
      }
    }
  }

  return Array.from(byIndex.entries()).map(([index, msgs]) => ({
    index,
    reason: msgs.join('; '),
  }));
}

/**
 * Flush queued activities to the server in batches of up to 200.
 * If a 422 validation error occurs, validates locally first, moves unsendable items
 * to rejected_activities.json with reason and timestamp, logs WARN, and continues
 * uploading the remaining valid items.
 *
 * @param {Object} apiClient
 * @param {Object} activityQueue
 * @param {Object} options
 * @returns {Promise<{accepted: number, duplicates: number, rejected: number}>}
 */
async function flushActivityQueue(apiClient, activityQueue, options = {}) {
  const {
    batchSize = 200,
    maxBatches = Infinity,
    logPrefix = '',
  } = options;

  const prefix = logPrefix ? `${logPrefix} ` : '';
  let totalAccepted = 0;
  let totalDuplicates = 0;
  let totalRejected = 0;
  let batchesCompleted = 0;

  while (activityQueue.size() > 0 && batchesCompleted < maxBatches) {
    const batch = activityQueue.peek(batchSize);
    if (batch.length === 0) break;

    try {
      const res = await apiClient.activities(batch);
      const accepted = res?.accepted || 0;
      const duplicates = res?.duplicates || 0;
      totalAccepted += accepted;
      totalDuplicates += duplicates;

      activityQueue.remove(batch.length);
      batchesCompleted++;

      logger.info(
        `${prefix}Activities uploaded: accepted=${accepted}, duplicates=${duplicates} (remaining in queue: ${activityQueue.size()})`
      );
    } catch (err) {
      if (err.status !== 422) {
        logger.warn(
          `${prefix}Failed to upload ${batch.length} activities (retained in offline queue): ${err.message}`
        );
        break;
      }

      // 422 Unprocessable Entity -> Isolate poison-pill items without dropping valid ones
      const localInvalid = [];
      for (let i = 0; i < batch.length; i++) {
        const check = validateActivity(batch[i]);
        if (!check.valid) {
          localInvalid.push({
            index: i,
            reason: check.reasons.join(' '),
          });
        }
      }

      if (localInvalid.length > 0) {
        const moved = activityQueue.rejectFromBatch(batch.length, localInvalid);
        totalRejected += moved;
        logger.warn(
          `${prefix}Rejected ${moved} invalid activities to rejected_activities.json after 422; continuing remaining batch.`
        );
        continue;
      }

      // All items passed local validation; check server per-index errors
      const serverInvalid = extractServerErrorsByIndex(err.data, batch.length);
      if (serverInvalid.length > 0) {
        const moved = activityQueue.rejectFromBatch(batch.length, serverInvalid);
        totalRejected += moved;
        logger.warn(
          `${prefix}Rejected ${moved} server-rejected (422) activities to rejected_activities.json; continuing remaining batch.`
        );
        continue;
      }

      // Generic 422 with no per-index error key: isolate items one by one so valid items are never blocked
      if (batch.length === 1) {
        const moved = activityQueue.rejectFromBatch(1, [
          { index: 0, reason: err.message || 'Server returned 422 Unprocessable Entity' },
        ]);
        totalRejected += moved;
        logger.warn(
          `${prefix}Rejected ${moved} unsendable activity (422) to rejected_activities.json.`
        );
        continue;
      }

      const fallbackRejections = [];
      const acceptedIndices = [];
      let networkAborted = false;

      for (let i = 0; i < batch.length; i++) {
        try {
          const singleRes = await apiClient.activities([batch[i]]);
          totalAccepted += singleRes?.accepted || 0;
          totalDuplicates += singleRes?.duplicates || 0;
          acceptedIndices.push(i);
        } catch (singleErr) {
          if (singleErr.status === 422) {
            fallbackRejections.push({
              index: i,
              reason: singleErr.message || 'Server returned 422 Unprocessable Entity',
            });
          } else {
            logger.warn(
              `${prefix}Upload interrupted during 422 isolation (${singleErr.message}); remaining items retained in queue.`
            );
            networkAborted = true;
            break;
          }
        }
      }

      if (fallbackRejections.length > 0) {
        const moved = activityQueue.rejectFromBatch(batch.length, fallbackRejections);
        totalRejected += moved;
        logger.warn(
          `${prefix}Rejected ${moved} activities to rejected_activities.json after 422 isolation.`
        );
      }

      // Remove already-accepted items from head (accounting for indices removed by rejectFromBatch)
      if (acceptedIndices.length > 0) {
        const rejectedSet = new Set(fallbackRejections.map((r) => r.index));
        let remainingAcceptedCount = 0;
        let stopRemoving = false;
        for (let i = 0; i < batch.length; i++) {
          if (rejectedSet.has(i)) continue;
          if (!stopRemoving && acceptedIndices.includes(i)) {
            remainingAcceptedCount++;
          } else {
            stopRemoving = true;
          }
        }
        if (remainingAcceptedCount > 0) {
          activityQueue.remove(remainingAcceptedCount);
        }
      }

      if (networkAborted) {
        break;
      }

      batchesCompleted++;
    }
  }

  return {
    accepted: totalAccepted,
    duplicates: totalDuplicates,
    rejected: totalRejected,
  };
}

module.exports = {
  extractServerErrorsByIndex,
  flushActivityQueue,
};
