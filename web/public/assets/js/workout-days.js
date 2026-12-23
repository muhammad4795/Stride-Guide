(() => {
  'use strict';
  const formatter = new Intl.DateTimeFormat('en-CA', {timeZone:'Asia/Kuala_Lumpur',year:'numeric',month:'2-digit',day:'2-digit'});
  function day(value) {
    const date = new Date(value);
    if (!value || Number.isNaN(date.getTime())) return null;
    const parts = Object.fromEntries(formatter.formatToParts(date).map(p => [p.type,p.value]));
    return `${parts.year}-${parts.month}-${parts.day}`;
  }
  window.strideWorkoutGroups = (items, now = new Date()) => {
    const today = day(now);
    const groups = [
      {key:'today',label:'Today’s runs · Malaysia time',items:[]},
      {key:'previous',label:'Previous runs',items:[]},
      {key:'future',label:'Future-dated runs · check start time',items:[]},
      {key:'unknown',label:'Runs without a known start date',items:[]}
    ];
    for (const item of items) {
      const date = day(item.started_at);
      groups[date === null ? 3 : date === today ? 0 : date < today ? 1 : 2].items.push(item);
    }
    return groups;
  };
})();
