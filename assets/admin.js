jQuery(function ($) {
  'use strict';
  var cfg = window.woghCfg || {};

  /* 页面卸载标记：刷新/关闭页面会中断在途 AJAX，此时不再弹"网络错误" */
  var unloading = false;
  $(window).on('beforeunload pagehide', function () { unloading = true; });

  function noty(msg, ok) {
    $('<div>').css({
      position: 'fixed', right: 20, bottom: 20, zIndex: 999999, padding: '12px 18px',
      borderRadius: 8, color: '#fff', background: ok ? '#00a32a' : '#b32d2e',
      boxShadow: '0 4px 12px rgba(0,0,0,.25)'
    }).text(msg).appendTo('body').delay(3500).fadeOut(400, function () { $(this).remove(); });
  }

  /* 把 AJAX 失败翻译成可定位的信息，而不是笼统"网络错误" */
  function errMsg(xhr, status, fallback) {
    if (unloading || status === 'abort') return '';   // 刷新页面导致的中断，静默
    if (xhr && xhr.responseJSON && xhr.responseJSON.data) {
      var d = xhr.responseJSON.data;
      return typeof d === 'string' ? d : JSON.stringify(d).slice(0, 200);
    }
    var code = xhr ? xhr.status : 0;
    var body = xhr && xhr.responseText ? xhr.responseText.replace(/\s+/g, ' ').slice(0, 160) : '';
    return (fallback || '请求失败') + '（' + status + '，HTTP ' + code + '）' + (body ? '：' + body : '');
  }

  function ajax(action, data) {
    return $.ajax({
      url: cfg.ajaxUrl, type: 'POST', dataType: 'json', timeout: 300000,
      data: $.extend({ action: action, nonce: cfg.nonce }, data)
    });
  }

  function logLine(line) {
    var $log = $('#wogh-log').show();
    $log.append(line + '\n');
    $log.scrollTop($log[0].scrollHeight);
  }

  function refreshStatus() {
    ajax('wogh_sync_status', {}).done(function (r) {
      if (!r.success) return;
      var d = r.data;
      $('#wogh-status').text('共 ' + d.total + ' 张，已转存 ' + d.done + '，可重试失败 ' + d.failed + '，已跳过(缺文件等) ' + (d.skipped || 0) + '，后端 ' + d.backend);
    }).fail(function () { /* 状态刷新失败不打扰 */ });
  }
  refreshStatus();

  /* 测试连接 */
  $('#wogh-test-conn').on('click', function () {
    var $b = $(this), $r = $('#wogh-conn-result');
    $b.prop('disabled', true); $r.css('color', '#666').text('测试中…');
    ajax('wogh_test_conn', {}).done(function (res) {
      $b.prop('disabled', false);
      if (!res.success) { $r.css('color', '#b32d2e').text('❌ ' + (res.data || '失败')); return; }
      $r.css('color', res.data.ok ? '#00a32a' : '#b32d2e').text((res.data.ok ? '✅ ' : '❌ ') + res.data.msg);
    }).fail(function (xhr, status) {
      $b.prop('disabled', false);
      var m = errMsg(xhr, status, '连接测试失败');
      if (m) $r.css('color', '#b32d2e').text('❌ ' + m);
    });
  });

  /* 立即检查更新 */
  $('#wogh-check-update').on('click', function () {
    var $b = $(this), $r = $('#wogh-update-result');
    $b.prop('disabled', true); $r.css('color', '#666').text('检查中…');
    ajax('wogh_check_update', {}).done(function (res) {
      $b.prop('disabled', false);
      if (!res.success) { $r.css('color', '#b32d2e').text('❌ ' + (res.data || '检查失败')); return; }
      var d = res.data;
      if (d.error) { $r.css('color', '#b32d2e').text('⚠️ ' + d.error); return; }
      if (d.has_update) {
        $r.css('color', '#00a32a').html('✅ 发现新版本 <b>v' + d.new_version + '</b> → 去 <a href="plugins.php">插件页</a> 点击「现在更新」');
      } else {
        $r.css('color', '#00a32a').text('✅ 已是最新版本（当前 ' + d.current + '，Release 最新 ' + d.latest + '）');
      }
    }).fail(function (xhr, status) {
      $b.prop('disabled', false);
      var m = errMsg(xhr, status, '检查更新请求失败');
      if (m) $r.css('color', '#b32d2e').text('❌ ' + m);
    });
  });

  /* 测试上传 */
  $('#wogh-test-upload').on('click', function () {
    var file = document.getElementById('wogh-test-file').files[0];
    var $b = $(this), $r = $('#wogh-upload-result');
    if (!file) { noty('先选一张图片', false); return; }
    var fd = new FormData();
    fd.append('action', 'wogh_upload_test');
    fd.append('nonce', cfg.nonce);
    fd.append('image_file', file);
    $b.prop('disabled', true); $r.css('color', '#666').text('上传中…');
    $.ajax({ url: cfg.ajaxUrl, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json', timeout: 180000 })
      .done(function (res) {
        $b.prop('disabled', false);
        if (!res.success) { $r.css('color', '#b32d2e').text('❌ ' + (res.data || '失败')); return; }
        $r.css('color', '#00a32a').html('✅ ' + res.data.note + '（HTTP ' + res.data.http + '）<br><a href="' + res.data.url + '" target="_blank">' + res.data.url + '</a>');
        refreshStatus();
      }).fail(function (xhr, status) {
        $b.prop('disabled', false);
        var m = errMsg(xhr, status, '上传请求失败');
        if (m) $r.css('color', '#b32d2e').text('❌ ' + m);
      });
  });

  /* 通用批处理循环：累计进度；中断/失败给出具体原因 */
  function batchLoop(action, btn, doneText) {
    var $b = $(btn), processed = 0, failed = 0;
    $b.prop('disabled', true);
    logLine('--- ' + doneText + ' ---');

    function finish() { $b.prop('disabled', false); refreshStatus(); }

    function step() {
      if (unloading) { finish(); return; }
      ajax(action, {}).done(function (r) {
        if (!r.success) { noty(r.data || (doneText + '失败'), false); finish(); return; }
        var d = r.data;
        if (d.log && d.log.length) logLine(d.log.join('\n'));
        if (typeof d.ok === 'number') processed += d.ok;
        if (typeof d.fail === 'number') failed += d.fail;
        if (typeof d.bad === 'number') processed += d.ok || 0;
        $('#wogh-status').text(doneText + '中：成功 ' + processed + '，失败 ' + failed);
        if (d.finished) {
          finish();
          noty(doneText + ' 完成（成功 ' + processed + '，失败 ' + failed + '）', true);
        } else {
          setTimeout(step, 50);
        }
      }).fail(function (xhr, status) {
        finish();
        var m = errMsg(xhr, status, doneText + '请求失败');
        if (m) { logLine('✗ ' + m); noty(m, false); }
      });
    }
    step();
  }

  /* ── 批量转存 / 重试失败：交给服务器后台任务（WP-Cron 链），关闭浏览器也会继续 ── */
  var bgTimer = null;

  function renderJob(job) {
    if (!job) return;
    if (job.done) {
      $('#wogh-status').text(job.cancelled ? '后台任务已取消' : '后台任务完成：' + (job.message || ''));
    } else {
      $('#wogh-status').text('⏳ 后台任务运行中（可关闭页面，服务器会继续）：已处理 ' + (job.processed || 0) + '，失败 ' + (job.failed || 0));
    }
  }

  function pollBg() {
    ajax('wogh_bg_status', {}).done(function (r) {
      if (!r.success) return;
      var job = r.data.job;
      renderJob(job);
      if (r.data.running) {
        if (!bgTimer) bgTimer = setInterval(pollBg, 2500);
      } else if (bgTimer) {
        clearInterval(bgTimer); bgTimer = null;
        refreshStatus();
        if (job && !job.cancelled) noty(job.message || '后台任务完成', true);
      }
    });
  }

  function startBg(task, btn) {
    var $b = $(btn);
    $b.prop('disabled', true);
    ajax('wogh_bg_start', { task: task }).done(function (r) {
      $b.prop('disabled', false);
      if (!r.success) { noty(r.data || '启动失败', false); return; }
      logLine('--- 后台任务已启动（关闭浏览器不影响），可继续工作 ---');
      renderJob(r.data.job);
      if (!bgTimer) bgTimer = setInterval(pollBg, 2500);
    }).fail(function (xhr, status) {
      $b.prop('disabled', false);
      var m = errMsg(xhr, status, '启动后台任务失败');
      if (m) noty(m, false);
    });
  }

  $('#wogh-sync').on('click', function () { startBg('sync', this); });
  $('#wogh-retry').on('click', function () { startBg('retry', this); });
  $('#wogh-check').on('click', function () { batchLoop('wogh_check_links', this, '外链检测'); });
  $('#wogh-cancel-bg').on('click', function () { ajax('wogh_bg_cancel', {}).done(function (r) { if (r.success) noty(r.data.message, true); }); });

  // 打开页面时如果已有后台任务在跑，自动接着显示进度
  pollBg();

  $('#wogh-unify').on('click', function () {
    var $b = $(this);
    $b.prop('disabled', true);
    ajax('wogh_unify_urls', {}).done(function (r) {
      $b.prop('disabled', false);
      if (r.success) { noty(r.data.message, true); logLine('✓ ' + r.data.message + '（' + r.data.base + '）'); }
      else noty(r.data || '统一失败', false);
    }).fail(function (xhr, status) {
      $b.prop('disabled', false);
      var m = errMsg(xhr, status, '统一外链失败');
      if (m) noty(m, false);
    });
  });

  $('#wogh-clear').on('click', function () {
    if (!confirm('清除后附件将重新视为未转存（GitHub 仓库文件不受影响）。确认？')) return;
    ajax('wogh_clear_records', {}).done(function (r) {
      if (r.success) { noty(r.data, true); refreshStatus(); }
      else noty(r.data || '失败', false);
    }).fail(function (xhr, status) { var m = errMsg(xhr, status, '清除失败'); if (m) noty(m, false); });
  });
});
