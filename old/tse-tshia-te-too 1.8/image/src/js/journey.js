// 路線規劃結果（這一版先佔位；TDX 旅運規劃在下一階段加入）
(function (App) {
  'use strict';
  App.journey = { hasResults: function () { return false; } };
  App.on('search', function () {
    $('#search-error').text('路線規劃正在改寫成 PHP 版，下一個版本就會加入。').prop('hidden', false);
  });
  App.on('search-error', function (msg) { $('#search-error').text(msg).prop('hidden', !msg); });
})(window.App);
