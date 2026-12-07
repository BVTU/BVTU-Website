/**
 * receipt-batch.js — many receipts in, one voucher line each.
 *
 * Used by lp-voucher-new.php and lp-voucher-edit.php, from the drop zone and
 * the "Add receipts" button. Each page supplies addRow(), firstFreeRowId(),
 * showLocalPreview() and uploadAndScan() (which returns its fetch promise).
 *
 * Why rows are reserved up front: a row only looks occupied once its scan
 * comes back and writes receipt_path. Choosing rows as each upload started
 * meant every file in a batch saw the same empty row, so receipt 1 filled the
 * line and the rest were stacked onto it as extra receipts. Each file now
 * takes its row before any upload starts, and rowIsUntouched() refuses a
 * reserved row, so the phone path cannot land on one mid-batch either.
 *
 * Scans run a few at a time rather than all at once: each is a Vision call,
 * and a folder of twenty would otherwise fire twenty together.
 */
(function () {
  var PARALLEL = 3;
  var OK_EXT = /\.(jpe?g|png|webp|gif|heic|heif|pdf)$/i;

  /* Mac browsers often give HEIC an empty type, so the name decides then. */
  function isReceiptFile(f) {
    if (f.type && (f.type.indexOf('image/') === 0 || f.type === 'application/pdf')) return true;
    return !f.type && OK_EXT.test(f.name || '');
  }

  function reserveRow() {
    var id = firstFreeRowId();
    if (!id) id = addRow();
    var tr = document.getElementById('row-' + id);
    if (tr) tr.dataset.batchReserved = '1';
    return id;
  }

  function release(id) {
    var tr = document.getElementById('row-' + id);
    if (tr) delete tr.dataset.batchReserved;
  }

  function attached(job) {
    var el = document.getElementById('rpath-' + job.id);
    return !!(el && String(el.value).trim());
  }

  /* A receipt that was saved but could not be read. Remembered on its row so
   * a later upload that does read takes over: the warning clears, the line
   * is filled from it, and if it is the same file the unread copy is dropped
   * rather than attached twice. */
  window.bvtuMarkUnread = function (rowId, path, sha) {
    var tr = document.getElementById('row-' + rowId);
    if (!tr || !path) return;
    var list = rowUnread(tr);
    list.push({ path: String(path), sha: sha || '' });
    tr.dataset.unread = JSON.stringify(list);
  };

  function rowUnread(tr) {
    try {
      var l = JSON.parse((tr && tr.dataset.unread) || '[]');
      return Object.prototype.toString.call(l) === '[object Array]' ? l : [];
    } catch (e) { return []; }
  }

  /* Call when an upload on this row has been read, before it is attached.
   * Clears the row's warning. Returns:
   *   null  — the row had no unread receipt; decide as usual
   *   true  — every receipt on the line was unread and nothing was typed in:
   *           this reading is the line's first and fills it
   *   false — keep the line as it is (amounts were typed in, or a receipt on
   *           it was read): attach this one beside them
   * The answer is final for that row. Dropping a same-file unread copy can
   * leave the line empty, and "empty" must not be read as "fill it in". */
  window.bvtuRowReadOk = function (rowId, sha) {
    var tr = document.getElementById('row-' + rowId);
    if (!tr) return null;
    var unread = rowUnread(tr);
    var paths = unread.map(function (u) { return u.path; });
    unread.forEach(function (u) {
      if (!sha || u.sha !== sha) return;
      var list = rowReceipts(rowId);
      for (var i = 0; i < list.length; i++) {
        if (list[i].path === u.path) { removeRowReceiptAt(rowId, i); break; }
      }
    });
    var allUnread = unread.length > 0 && rowReceipts(rowId).every(function (r) {
      return paths.indexOf(r.path) !== -1;
    });
    /* Figures typed in by hand, as the warning asked, are the claim. The
     * reading is then attached beside them and compared, never written over
     * or added to them. */
    // The visible amount counts too: typed before a category is chosen, it
    // has not reached the six category fields yet.
    var shown = document.getElementById('amt-' + rowId);
    var typed = (shown && parseFloat(shown.value) > 0) ||
      ['travel_amt', 'meals', 'gifts', 'misc', 'office', 'phone'].some(function (k) {
        var el = tr.querySelector('[name="' + k + '[]"]');
        return el && parseFloat(el.value) > 0;
      });
    delete tr.dataset.unread;
    var lbl = tr.querySelector('.scan-error-label');
    if (lbl) lbl.remove();
    // The amber row came from the failure; a scan's own concern keeps its label.
    if (!tr.querySelector('.flag-label')) tr.classList.remove('row-flag');
    if (typeof renderReceipts === 'function') renderReceipts(rowId);
    if (!unread.length) return null;
    return allUnread && !typed;
  };

  /* The receipt the line's figures came off goes first: the first receipt is
   * the one the saved fingerprint and scan fields belong to, and removing it
   * is what clears them. An unread receipt it took over from stays, after it. */
  window.bvtuMakePrimary = function (rowId, path) {
    var list = rowReceipts(rowId);
    for (var i = 1; i < list.length; i++) {
      if (list[i].path === path) {
        list.unshift(list.splice(i, 1)[0]);
        setRowReceipts(rowId, list);
        if (typeof renderReceipts === 'function') renderReceipts(rowId);
        return;
      }
    }
  };

  window.bvtuReceiptBatch = function (fileList) {
    var files = Array.prototype.filter.call(fileList || [], isReceiptFile);
    var skipped = (fileList ? fileList.length : 0) - files.length;
    if (!files.length) {
      if (skipped && typeof showToast === 'function') showToast('⚠ Only photos and PDFs can be read');
      return;
    }

    var jobs = files.map(function (file) {
      var id = reserveRow();
      showLocalPreview(id, file);
      return { file: file, id: id };
    });

    var next = 0, done = 0;
    function startOne() {
      if (next >= jobs.length) return;
      var job = jobs[next++];
      var p;
      try { p = uploadAndScan(job.file, job.id); } catch (e) { p = null; }
      Promise.resolve(p).catch(function () {}).then(function () {
        release(job.id);
        done++;
        if (done === jobs.length) {
          /* uploadAndScan resolves on failure too, having already flagged the
           * row, so success is read off the rows: a receipt that is attached. */
          var added = jobs.filter(attached).length;
          var msg = (added === jobs.length ? '✅ ' : '⚠ ') + added + ' of ' + jobs.length
                  + (jobs.length === 1 ? ' receipt' : ' receipts') + ' added';
          /* Attached but not read: the row says why, and this keeps the
           * batch total from reading as though nothing went wrong. */
          var unread = jobs.filter(function (j) {
            var w = document.getElementById('receipt-wrap-' + j.id);
            return attached(j) && w && w.querySelector('.scan-error-label');
          }).length;
          if (unread) msg = msg.replace(/^✅/, '⚠') + ' · ' + unread + ' not read — fill in by hand';
          if (skipped) msg += ' · ' + skipped + ' not a photo or PDF';
          if (typeof showToast === 'function') showToast(msg);
        } else {
          startOne();
        }
      });
    }
    for (var i = 0; i < Math.min(PARALLEL, jobs.length); i++) startOne();
  };
})();
