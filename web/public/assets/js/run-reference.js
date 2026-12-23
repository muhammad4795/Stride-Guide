(() => {
  'use strict';
  const polarRunningTypes = new Set([
    'RUNNING', 'JOGGING', 'ROAD_RUNNING', 'TRAIL_RUNNING',
    'TREADMILL_RUNNING', 'TRACK_AND_FIELD_RUNNING', 'ULTRARUNNING_RUNNING'
  ]);
  window.strideRunReference = {
    unclassified: record => record?.source === 'manual' &&
      (record.sport_type == null || record.sport_type.trim() === ''),
    isRunning: record => record?.source === 'polar'
      ? polarRunningTypes.has(record.sport_type)
      : record?.source === 'manual' &&
        (record.sport_type === 'running' || polarRunningTypes.has(record.sport_type))
  };
})();
