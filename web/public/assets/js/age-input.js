(() => {
  'use strict';
  window.strideAge={parse(value){const text=String(value).trim();if(text==='')return null;if(!/^\d+$/.test(text))throw new Error('Enter a whole number from 0 to 130, or leave blank.');const age=Number(text);if(!Number.isSafeInteger(age)||age>130)throw new Error('Enter a whole number from 0 to 130, or leave blank.');return age;}};
})();
