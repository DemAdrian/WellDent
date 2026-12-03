// WellDent+ — small progressive enhancements. Every page works without JS except dialogs.
(function () {
  'use strict';

  // Open a <dialog> from any [data-open="#id"] trigger, prefilling fields from data-fill (JSON).
  function openDialog(selector, fill) {
    var dlg = document.querySelector(selector);
    if (!dlg) return;
    if (fill) {
      Object.keys(fill).forEach(function (name) {
        var el = dlg.querySelector('[name="' + name + '"]');
        if (el) el.value = fill[name] == null ? '' : fill[name];
        var text = dlg.querySelector('[data-text="' + name + '"]');
        if (text) text.textContent = fill[name];
      });
    }
    dlg.dispatchEvent(new CustomEvent('dialog:open', { detail: fill || {} }));
    dlg.showModal();
  }

  document.addEventListener('click', function (e) {
    var trigger = e.target.closest('[data-open]');
    if (trigger) {
      e.preventDefault();
      openDialog(trigger.getAttribute('data-open'), trigger.dataset.fill ? JSON.parse(trigger.dataset.fill) : null);
      return;
    }
    if (e.target.closest('dialog .close')) {
      e.target.closest('dialog').close();
    }
  });

  // Confirm destructive actions.
  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // Picking a procedure from the price list fills in its standard fee. The amount stays editable:
  // it is only replaced while empty or still holding the fee filled in last time.
  function applyFee(proc) {
    var form = proc.form;
    var amount = form && form.elements[proc.getAttribute('data-fee-field')];
    if (!amount) return;
    var name = proc.value.trim().toLowerCase();
    var match = null;
    Array.prototype.some.call(proc.list ? proc.list.options : [], function (o) {
      if (o.hasAttribute('data-fee') && o.value.toLowerCase() === name) { match = o; return true; }
      return false;
    });
    var hint = form.querySelector('[data-fee-hint]');
    if (hint) {
      hint.hidden = !match;
      hint.textContent = match ? 'Standard fee for ' + match.value + ': ' + match.label + '. You can change the amount.' : '';
    }
    if (match && (amount.value === '' || amount.value === amount.dataset.prefilled)) {
      amount.value = match.getAttribute('data-fee');
      amount.dataset.prefilled = amount.value;
    }
  }
  function resetFee(form) {
    form.querySelectorAll('[data-fee-field]').forEach(function (proc) {
      var amount = form.elements[proc.getAttribute('data-fee-field')];
      if (amount) { amount.value = ''; delete amount.dataset.prefilled; }
    });
    var hint = form.querySelector('[data-fee-hint]');
    if (hint) hint.hidden = true;
  }
  document.addEventListener('input', function (e) {
    if (e.target.matches('[data-fee-field]')) applyFee(e.target);
  });

  // Auto-submit selects such as the inline appointment status picker.
  document.addEventListener('change', function (e) {
    if (e.target.matches('[data-autosubmit]')) e.target.form.submit();
  });

  // One searchable patient field: a type-ahead input replaces the <select>, which stays as the
  // submitted value (and as the fallback without JavaScript).
  document.querySelectorAll('[data-patient-combo]').forEach(function (wrap) {
    var select = document.getElementById(wrap.dataset.patientCombo);
    var input = wrap.querySelector('input');
    var list = wrap.querySelector('datalist');
    if (!select || !input || !list) return;
    var idByText = {};
    Array.from(select.options).forEach(function (o) {
      if (!o.value) return;
      var text = o.textContent.trim() + (o.dataset.record ? ' · ' + o.dataset.record : '');
      idByText[text] = o.value;
      var suggestion = document.createElement('option');
      suggestion.value = text;
      list.appendChild(suggestion);
      if (o.selected) input.value = text;
    });
    function sync() {
      var text = input.value.trim();
      var id = idByText[text] || '';
      select.value = id;
      input.setCustomValidity(text === '' ? 'Choose a patient.' : (id ? '' : 'Pick a patient from the suggestions.'));
    }
    input.addEventListener('input', sync);
    sync();
    var label = document.querySelector('label[for="' + select.id + '"]');
    if (label) label.htmlFor = input.id;
    select.required = false;
    select.hidden = true;
    wrap.hidden = false;
  });

  // ---------- styled dropdowns ----------
  // Each <select> gets a designed button and option list. The real select stays underneath as the
  // value that is submitted and validated, so forms behave exactly as before. Touch screens keep
  // the phone's own picker, which is easier to use there.
  var nativeValue = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
  var nativeIndex = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'selectedIndex');
  var openDropdown = null;
  var dropdownCount = 0;

  function enhanceSelect(select) {
    if (select.multiple || select.hidden || select.dataset.enhanced) return;
    select.dataset.enhanced = '1';
    var uid = 'dd' + (++dropdownCount);
    var wrap = document.createElement('div');
    wrap.className = 'dd';
    if (select.closest('.appt .actions')) wrap.classList.add('dd-sm');
    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(select);
    select.classList.add('dd-native');
    select.tabIndex = -1;
    select.setAttribute('aria-hidden', 'true');

    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'dd-button';
    button.setAttribute('aria-haspopup', 'listbox');
    button.setAttribute('aria-expanded', 'false');
    button.setAttribute('aria-controls', uid + '-list');
    var labelText = document.createElement('span');
    labelText.className = 'dd-value';
    button.appendChild(labelText);
    wrap.appendChild(button);
    // Labels now point at the button, so clicking a label opens the list.
    if (select.id) {
      document.querySelectorAll('label[for="' + select.id + '"]').forEach(function (l) {
        button.id = uid + '-btn';
        l.htmlFor = button.id;
      });
    }
    if (!button.id && select.getAttribute('aria-label')) button.setAttribute('aria-label', select.getAttribute('aria-label'));

    var list = document.createElement('ul');
    list.className = 'dd-list';
    list.id = uid + '-list';
    list.setAttribute('role', 'listbox');
    list.hidden = true;
    wrap.appendChild(list);

    var active = -1;
    var typed = '';
    var typedTimer;

    function render() {
      var opt = select.options[nativeIndex.get.call(select)];
      labelText.textContent = opt ? opt.textContent : '';
      wrap.classList.toggle('dd-placeholder', !opt || opt.value === '');
      button.disabled = select.disabled;
      wrap.dataset.value = opt ? opt.value : '';
    }
    // Keep the button in step when other scripts set the value (dialogs, the dental chart).
    Object.defineProperty(select, 'value', {
      configurable: true,
      get: function () { return nativeValue.get.call(this); },
      set: function (v) { nativeValue.set.call(this, v); render(); }
    });
    Object.defineProperty(select, 'selectedIndex', {
      configurable: true,
      get: function () { return nativeIndex.get.call(this); },
      set: function (v) { nativeIndex.set.call(this, v); render(); }
    });
    select.addEventListener('change', render);
    if (select.form) select.form.addEventListener('reset', function () { setTimeout(render); });

    function buildList() {
      list.innerHTML = '';
      Array.prototype.forEach.call(select.options, function (o, i) {
        if (o.hidden) return;
        var li = document.createElement('li');
        li.className = 'dd-option';
        li.id = uid + '-o' + i;
        li.dataset.index = i;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', o.selected ? 'true' : 'false');
        if (o.disabled) li.setAttribute('aria-disabled', 'true');
        if (o.value === '') li.classList.add('dd-option-empty');
        li.textContent = o.textContent;
        list.appendChild(li);
      });
    }
    function items() { return Array.prototype.slice.call(list.querySelectorAll('.dd-option:not([aria-disabled])')); }
    function setActive(li) {
      list.querySelectorAll('.dd-active').forEach(function (x) { x.classList.remove('dd-active'); });
      if (!li) { button.removeAttribute('aria-activedescendant'); active = -1; return; }
      li.classList.add('dd-active');
      active = +li.dataset.index;
      button.setAttribute('aria-activedescendant', li.id);
      var top = li.offsetTop, bottom = top + li.offsetHeight;
      if (top < list.scrollTop) list.scrollTop = top - 6;
      else if (bottom > list.scrollTop + list.clientHeight) list.scrollTop = bottom - list.clientHeight + 6;
    }
    function place() {
      // Fixed position so cards, tables and dialogs never clip the list; opens upward near the bottom.
      var r = button.getBoundingClientRect();
      var below = window.innerHeight - r.bottom - 12, above = r.top - 12;
      var up = below < 220 && above > below;
      list.style.left = r.left + 'px';
      list.style.minWidth = r.width + 'px';
      list.style.maxWidth = Math.max(r.width, Math.min(360, window.innerWidth - r.left - 12)) + 'px';
      list.style.maxHeight = Math.max(140, Math.min(300, up ? above : below)) + 'px';
      list.style.top = up ? '' : (r.bottom + 6) + 'px';
      list.style.bottom = up ? (window.innerHeight - r.top + 6) + 'px' : '';
      list.classList.toggle('dd-up', up);
    }
    function open() {
      if (button.disabled || !list.hidden) return;
      if (openDropdown) openDropdown.close();
      buildList();
      list.hidden = false;
      wrap.classList.add('dd-open');
      button.setAttribute('aria-expanded', 'true');
      place();
      setActive(list.querySelector('[aria-selected="true"]:not([aria-disabled])') || items()[0]);
      openDropdown = { close: close, wrap: wrap };
    }
    function close() {
      if (list.hidden) return;
      list.hidden = true;
      wrap.classList.remove('dd-open');
      button.setAttribute('aria-expanded', 'false');
      setActive(null);
      if (openDropdown && openDropdown.wrap === wrap) openDropdown = null;
    }
    function choose(index) {
      var o = select.options[index];
      if (!o || o.disabled) return;
      close();
      button.focus();
      if (nativeIndex.get.call(select) === index) return;
      nativeIndex.set.call(select, index);
      render();
      select.dispatchEvent(new Event('input', { bubbles: true }));
      select.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function move(step) {
      var all = items();
      if (!all.length) return;
      var pos = all.findIndex(function (li) { return +li.dataset.index === active; });
      setActive(all[Math.max(0, Math.min(all.length - 1, pos + step))]);
    }

    button.addEventListener('click', function () { list.hidden ? open() : close(); });
    list.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep focus on the button
    list.addEventListener('click', function (e) {
      var li = e.target.closest('.dd-option');
      if (li && !li.hasAttribute('aria-disabled')) choose(+li.dataset.index);
    });
    list.addEventListener('mousemove', function (e) {
      var li = e.target.closest('.dd-option:not([aria-disabled])');
      if (li && +li.dataset.index !== active) setActive(li);
    });
    button.addEventListener('keydown', function (e) {
      var isOpen = !list.hidden;
      switch (e.key) {
        case 'ArrowDown': case 'ArrowUp':
          e.preventDefault();
          if (!isOpen) open(); else move(e.key === 'ArrowDown' ? 1 : -1);
          return;
        case 'Home': case 'End':
          if (!isOpen) return;
          e.preventDefault();
          var all = items();
          setActive(e.key === 'Home' ? all[0] : all[all.length - 1]);
          return;
        case 'Enter': case ' ':
          if (e.key === ' ' && typed) break; // a space inside type-ahead text
          e.preventDefault();
          if (isOpen && active >= 0) choose(active); else open();
          return;
        case 'Escape':
          if (isOpen) { e.preventDefault(); e.stopPropagation(); close(); } // don't close a surrounding dialog
          return;
        case 'Tab':
          close();
          return;
      }
      if (e.key.length === 1 && !e.ctrlKey && !e.metaKey && !e.altKey) {
        // Type-ahead: jump to the first option starting with what was typed.
        clearTimeout(typedTimer);
        typed += e.key.toLowerCase();
        typedTimer = setTimeout(function () { typed = ''; }, 700);
        var match = Array.prototype.find.call(select.options, function (o) {
          return !o.disabled && !o.hidden && o.textContent.trim().toLowerCase().indexOf(typed) === 0;
        });
        if (!match) return;
        if (isOpen) setActive(document.getElementById(uid + '-o' + match.index));
        else choose(match.index);
      }
    });
    // A failed "required" check on the hidden select highlights and focuses the button instead.
    select.addEventListener('invalid', function () {
      wrap.classList.add('dd-invalid');
      button.focus();
    });
    select.addEventListener('change', function () { wrap.classList.remove('dd-invalid'); });
    render();
  }

  // ---------- styled calendar for date fields ----------
  // The date field stays a normal <input type="date"> (typing, validation and submitted value
  // are unchanged); a calendar button opens a designed month view in place of the browser's.
  var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  var WEEKDAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su']; // the clinic's weeks start on Monday
  var CAL_ICON = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15.5" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>';
  var pad2 = function (n) { return (n < 10 ? '0' : '') + n; };
  var isoDate = function (d) { return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()); };
  var parseDate = function (s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(s || '');
    return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
  };
  var addDays = function (d, n) { return new Date(d.getFullYear(), d.getMonth(), d.getDate() + n); };
  var addMonths = function (d, n) {
    var last = new Date(d.getFullYear(), d.getMonth() + n + 1, 0).getDate(); // keep Jan 31 → Feb 28, not Mar 3
    return new Date(d.getFullYear(), d.getMonth() + n, Math.min(d.getDate(), last));
  };

  function enhanceDate(input) {
    if (input.dataset.enhanced || input.readOnly) return;
    input.dataset.enhanced = '1';
    var uid = 'dp' + (++dropdownCount);
    var wrap = document.createElement('span');
    wrap.className = 'dp';
    if (input.style.width === 'auto') wrap.classList.add('dp-inline');
    input.parentNode.insertBefore(wrap, input);
    wrap.appendChild(input);

    var toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'dp-toggle';
    toggle.innerHTML = CAL_ICON;
    toggle.setAttribute('aria-label', 'Choose date');
    toggle.setAttribute('aria-haspopup', 'dialog');
    toggle.setAttribute('aria-expanded', 'false');
    wrap.appendChild(toggle);

    var pop = document.createElement('div');
    pop.className = 'dp-pop';
    pop.id = uid + '-cal';
    pop.setAttribute('role', 'dialog');
    pop.setAttribute('aria-label', 'Calendar');
    pop.hidden = true;
    wrap.appendChild(pop);
    toggle.setAttribute('aria-controls', pop.id);

    var view;   // first day of the month (or year, in month view) on screen
    var focus;  // the day keyboard navigation is on
    var mode = 'days';

    function bounds() { return { min: parseDate(input.min), max: parseDate(input.max) }; }
    function allowed(d) {
      var b = bounds();
      return !(b.min && d < b.min) && !(b.max && d > b.max);
    }
    function clamp(d) {
      var b = bounds();
      if (b.min && d < b.min) return b.min;
      if (b.max && d > b.max) return b.max;
      return d;
    }

    function render(focusGrid) {
      var selected = isoDate(parseDate(input.value) || new Date(0, 0, 1));
      var today = isoDate(new Date());
      var html = '';
      if (mode === 'days') {
        html += '<div class="dp-head">'
          + '<button type="button" class="dp-nav" data-step="-1" aria-label="Previous month">‹</button>'
          + '<button type="button" class="dp-title" aria-label="Choose month and year">' + MONTHS[view.getMonth()] + ' ' + view.getFullYear() + '</button>'
          + '<button type="button" class="dp-nav" data-step="1" aria-label="Next month">›</button></div>';
        html += '<div class="dp-grid" role="grid"><div class="dp-row dp-weekdays" role="row">';
        WEEKDAYS.forEach(function (w, i) { html += '<span role="columnheader" class="' + (i > 4 ? 'dp-weekend' : '') + '">' + w + '</span>'; });
        html += '</div>';
        var start = addDays(view, -((view.getDay() + 6) % 7)); // back to Monday
        for (var r = 0; r < 6; r++) {
          html += '<div class="dp-row" role="row">';
          for (var c = 0; c < 7; c++) {
            var d = addDays(start, r * 7 + c), iso = isoDate(d);
            var cls = ['dp-day'];
            if (d.getMonth() !== view.getMonth()) cls.push('is-other');
            if (iso === today) cls.push('is-today');
            if (iso === selected) cls.push('is-selected');
            if (c > 4) cls.push('dp-weekend');
            var ok = allowed(d);
            html += '<button type="button" role="gridcell" class="' + cls.join(' ') + '" data-date="' + iso + '"'
              + ' tabindex="' + (iso === isoDate(focus) ? '0' : '-1') + '"'
              + (iso === selected ? ' aria-selected="true"' : '')
              + (ok ? '' : ' disabled')
              + ' aria-label="' + d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() + '">' + d.getDate() + '</button>';
          }
          html += '</div>';
        }
        html += '</div>';
      } else {
        html += '<div class="dp-head">'
          + '<button type="button" class="dp-nav" data-step="-12" aria-label="Previous year">‹</button>'
          + '<button type="button" class="dp-title" aria-label="Back to days">' + view.getFullYear() + '</button>'
          + '<button type="button" class="dp-nav" data-step="12" aria-label="Next year">›</button></div><div class="dp-months">';
        var sel = parseDate(input.value);
        MONTHS.forEach(function (name, i) {
          var first = new Date(view.getFullYear(), i, 1), last = new Date(view.getFullYear(), i + 1, 0);
          var b = bounds();
          var ok = !(b.min && last < b.min) && !(b.max && first > b.max);
          var cls = 'dp-month' + (sel && sel.getFullYear() === view.getFullYear() && sel.getMonth() === i ? ' is-selected' : '')
            + (focus.getFullYear() === view.getFullYear() && focus.getMonth() === i ? ' is-focus' : '');
          html += '<button type="button" class="' + cls + '" data-month="' + i + '"' + (ok ? '' : ' disabled') + '>' + name.slice(0, 3) + '</button>';
        });
        html += '</div>';
      }
      var todayOk = allowed(new Date(new Date().setHours(0, 0, 0, 0)));
      html += '<div class="dp-foot">'
        + (input.required ? '<span></span>' : '<button type="button" class="dp-link" data-action="clear">Clear</button>')
        + '<button type="button" class="dp-link dp-today" data-action="today"' + (todayOk ? '' : ' disabled') + '>Today</button></div>';
      pop.innerHTML = html;
      if (focusGrid) {
        var target = pop.querySelector(mode === 'days' ? '.dp-day[tabindex="0"]' : '.dp-month.is-focus') || pop.querySelector('.dp-day:not([disabled]), .dp-month:not([disabled])');
        if (target) target.focus({ preventScroll: true }); // scrolling would close the calendar
      }
    }

    function place() {
      // Below the field if it fits, else above; either way clamped so it never leaves the window.
      var r = input.getBoundingClientRect();
      var margin = 12, gap = 6, vh = window.innerHeight;
      pop.style.maxHeight = (vh - margin * 2) + 'px';
      var w = pop.offsetWidth || 300, h = pop.offsetHeight || 360;
      var below = vh - r.bottom - gap - margin, above = r.top - gap - margin;
      var up = below < h && above > below;
      var top = up ? r.top - gap - h : r.bottom + gap;
      top = Math.max(margin, Math.min(top, vh - h - margin));
      pop.style.left = Math.max(margin, Math.min(r.left, window.innerWidth - w - margin)) + 'px';
      pop.style.top = top + 'px';
      pop.style.bottom = '';
      pop.classList.toggle('dp-up', up);
    }
    function open(focusGrid) {
      if (!pop.hidden || input.disabled) return;
      if (openDropdown) openDropdown.close();
      focus = clamp(parseDate(input.value) || new Date(new Date().setHours(0, 0, 0, 0)));
      view = new Date(focus.getFullYear(), focus.getMonth(), 1);
      mode = 'days';
      pop.hidden = false;
      wrap.classList.add('dp-open');
      toggle.setAttribute('aria-expanded', 'true');
      render(focusGrid);
      place();
      openDropdown = { close: close, wrap: wrap };
    }
    function close(refocus) {
      if (pop.hidden) return;
      pop.hidden = true;
      wrap.classList.remove('dp-open');
      toggle.setAttribute('aria-expanded', 'false');
      if (openDropdown && openDropdown.wrap === wrap) openDropdown = null;
      if (refocus) input.focus();
    }
    function pick(iso) {
      close(true);
      if (input.value === iso) return;
      input.value = iso;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function moveFocus(d) {
      focus = clamp(d);
      if (focus.getMonth() !== view.getMonth() || focus.getFullYear() !== view.getFullYear()) {
        view = new Date(focus.getFullYear(), focus.getMonth(), 1);
      }
      render(true);
    }

    toggle.addEventListener('click', function () { pop.hidden ? open(true) : close(true); });
    input.addEventListener('click', function () { open(false); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown' && e.altKey) {
        e.preventDefault();
        open(true);
      } else if (e.key === 'Escape' && !pop.hidden) {
        e.preventDefault(); e.stopPropagation();
        close(true);
      }
    });
    // Typing a date while the calendar is open moves the calendar along with it.
    input.addEventListener('input', function () {
      var d = parseDate(input.value);
      if (pop.hidden || !d) return;
      focus = d;
      view = new Date(d.getFullYear(), d.getMonth(), 1);
      mode = 'days';
      render(false);
    });
    pop.addEventListener('mousedown', function (e) {
      if (e.target.closest('button')) e.preventDefault(); // keep focus where it is; clicks still fire
    });
    pop.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b || b.disabled) return;
      if (b.dataset.date) { pick(b.dataset.date); return; }
      if (b.dataset.step) {
        var step = +b.dataset.step;
        view = mode === 'days' ? new Date(view.getFullYear(), view.getMonth() + step, 1) : new Date(view.getFullYear() + step / 12, 0, 1);
        focus = clamp(mode === 'days' ? addMonths(focus, step) : addMonths(focus, step));
        render(false);
        return;
      }
      if (b.classList.contains('dp-title')) {
        mode = mode === 'days' ? 'months' : 'days';
        view = mode === 'days' ? new Date(focus.getFullYear(), focus.getMonth(), 1) : new Date(view.getFullYear(), 0, 1);
        render(true);
        return;
      }
      if (b.dataset.month) {
        var m = +b.dataset.month;
        focus = clamp(new Date(view.getFullYear(), m, Math.min(focus.getDate(), new Date(view.getFullYear(), m + 1, 0).getDate())));
        view = new Date(view.getFullYear(), m, 1);
        mode = 'days';
        render(true);
        return;
      }
      if (b.dataset.action === 'today') pick(isoDate(new Date()));
      if (b.dataset.action === 'clear') pick('');
    });
    pop.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); return; }
      if (mode !== 'days' || !e.target.classList.contains('dp-day')) return;
      var moves = {
        ArrowLeft: function () { return addDays(focus, -1); },
        ArrowRight: function () { return addDays(focus, 1); },
        ArrowUp: function () { return addDays(focus, -7); },
        ArrowDown: function () { return addDays(focus, 7); },
        Home: function () { return addDays(focus, -((focus.getDay() + 6) % 7)); },
        End: function () { return addDays(focus, 6 - (focus.getDay() + 6) % 7); },
        PageUp: function () { return addMonths(focus, e.shiftKey ? -12 : -1); },
        PageDown: function () { return addMonths(focus, e.shiftKey ? 12 : 1); }
      };
      if (moves[e.key]) { e.preventDefault(); moveFocus(moves[e.key]()); }
    });
    // Leaving the calendar with Tab closes it.
    wrap.addEventListener('focusout', function (e) {
      if (!pop.hidden && e.relatedTarget && !wrap.contains(e.relatedTarget)) close(false);
    });
  }

  // ---------- time picker: hour / minute / AM-PM columns, minutes in the input's step ----------
  var CLOCK_ICON = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg>';
  var pad2 = function (n) { return (n < 10 ? '0' : '') + n; };

  function enhanceTime(input) {
    if (input.dataset.enhanced) return;
    input.dataset.enhanced = '1';
    var stepMin = Math.max(1, Math.round((parseInt(input.step, 10) || 60) / 60));
    var uid = 'tp' + (++dropdownCount);
    var wrap = document.createElement('span');
    wrap.className = 'dp tp';
    input.parentNode.insertBefore(wrap, input);

    // A button shows the time; the real value lives in a hidden field with the same name.
    var field = document.createElement('button');
    field.type = 'button';
    field.className = 'tp-field';
    field.id = input.id;
    field.setAttribute('aria-haspopup', 'dialog');
    field.setAttribute('aria-expanded', 'false');
    input.removeAttribute('id');
    input.type = 'hidden';
    wrap.appendChild(input);
    wrap.appendChild(field);

    var icon = document.createElement('span');
    icon.className = 'dp-toggle';
    icon.innerHTML = CLOCK_ICON;
    wrap.appendChild(icon);

    var pop = document.createElement('div');
    pop.className = 'dp-pop tp-pop';
    pop.id = uid + '-pop';
    pop.setAttribute('role', 'dialog');
    pop.setAttribute('aria-label', 'Choose time');
    pop.hidden = true;
    wrap.appendChild(pop);
    field.setAttribute('aria-controls', pop.id);

    // Allowed range from min/max (e.g. 09:00–16:00), in minutes after midnight.
    var toMin = function (s) { var m = /^(\d{2}):(\d{2})/.exec(s || ''); return m ? +m[1] * 60 + +m[2] : null; };
    var lo = toMin(input.min), hi = toMin(input.max);
    if (lo === null) lo = 0;
    if (hi === null) hi = 23 * 60 + 59;
    var hourLabel = function (h) { return (h % 12 || 12) + ' ' + (h < 12 ? 'AM' : 'PM'); };

    function parts() {
      var t = toMin(input.value);
      return t === null ? null : { h: Math.floor(t / 60), m: t % 60 };
    }
    function text(p) { return (p.h % 12 || 12) + ':' + pad2(p.m) + ' ' + (p.h < 12 ? 'AM' : 'PM'); }
    function label() {
      var p = parts();
      field.textContent = p ? text(p) : 'Select time';
      field.classList.toggle('is-empty', !p);
    }
    function set(p) {
      var v = pad2(p.h) + ':' + pad2(p.m);
      if (v === input.value) return;
      input.value = v;
      label();
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    }
    var inRange = function (h, m) { var t = h * 60 + m; return t >= lo && t <= hi; };
    function render() {
      var p = parts();
      var col = function (title, items) {
        var html = '<div class="tp-col" role="listbox" aria-label="' + title + '"><span class="tp-col-title">' + title + '</span>';
        items.forEach(function (it) {
          html += '<button type="button" role="option" class="tp-opt' + (it.on ? ' is-selected' : '') + '" data-' + it.kind + '="' + it.val + '"'
            + (it.on ? ' aria-selected="true"' : '') + (it.off ? ' disabled' : '') + '>' + it.text + '</button>';
        });
        return html + '</div>';
      };
      var hours = [], mins = [];
      for (var h = Math.floor(lo / 60); h <= Math.floor(hi / 60); h++) hours.push({ kind: 'h', val: h, text: hourLabel(h), on: p && p.h === h });
      for (var m = 0; m < 60; m += stepMin) {
        mins.push({ kind: 'm', val: m, text: pad2(m), on: p && p.m === m, off: p && !inRange(p.h, m) });
      }
      // An existing booking at an off-step minute still shows its own minute.
      if (p && p.m % stepMin) mins.push({ kind: 'm', val: p.m, text: pad2(p.m), on: true });
      pop.innerHTML = '<div class="tp-cols">' + col('Hour', hours) + col('Min', mins) + '</div>'
        + '<div class="dp-foot"><span class="muted small">' + (p ? text(p) : hourLabel(Math.floor(lo / 60)) + ' – ' + text({ h: Math.floor(hi / 60), m: hi % 60 })) + '</span>'
        + '<button type="button" class="dp-link dp-today" data-action="done">Done</button></div>';
    }
    function scrollToSelected() {
      pop.querySelectorAll('.tp-col').forEach(function (c) {
        var sel = c.querySelector('.is-selected');
        if (sel) c.scrollTop = sel.offsetTop - c.clientHeight / 2 + sel.offsetHeight / 2;
      });
    }
    function place() {
      var r = field.getBoundingClientRect();
      var margin = 12, gap = 6, vh = window.innerHeight;
      var w = pop.offsetWidth || 260, h = pop.offsetHeight || 320;
      var below = vh - r.bottom - gap - margin, above = r.top - gap - margin;
      var up = below < h && above > below;
      var top = up ? r.top - gap - h : r.bottom + gap;
      pop.style.top = Math.max(margin, Math.min(top, vh - h - margin)) + 'px';
      pop.style.left = Math.max(margin, Math.min(r.left, window.innerWidth - w - margin)) + 'px';
      pop.classList.toggle('dp-up', up);
    }
    function open() {
      if (!pop.hidden) return;
      if (openDropdown) openDropdown.close();
      pop.hidden = false;
      wrap.classList.add('dp-open');
      field.setAttribute('aria-expanded', 'true');
      render();
      place();
      scrollToSelected();
      openDropdown = { close: close, wrap: wrap };
    }
    function close(refocus) {
      if (pop.hidden) return;
      pop.hidden = true;
      wrap.classList.remove('dp-open');
      field.setAttribute('aria-expanded', 'false');
      if (openDropdown && openDropdown.wrap === wrap) openDropdown = null;
      if (refocus) field.focus();
    }

    field.addEventListener('click', function () { pop.hidden ? open() : close(true); });
    pop.addEventListener('mousedown', function (e) { if (e.target.closest('button')) e.preventDefault(); });
    pop.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b) return;
      if (b.dataset.action === 'done') { close(true); return; }
      if (b.disabled) return;
      // Picking an hour first starts at :00; a minute past the last start time snaps back into range.
      var p = parts() || { h: Math.floor(lo / 60), m: 0 };
      if (b.dataset.h) p.h = +b.dataset.h;
      if (b.dataset.m) p.m = +b.dataset.m;
      if (!inRange(p.h, p.m)) p.m = p.h * 60 + p.m > hi ? Math.floor((hi % 60) / stepMin) * stepMin : Math.ceil((lo % 60) / stepMin) * stepMin;
      set(p);
      var keep = [];
      pop.querySelectorAll('.tp-col').forEach(function (c) { keep.push(c.scrollTop); });
      render();
      pop.querySelectorAll('.tp-col').forEach(function (c, i) { c.scrollTop = keep[i]; });
    });
    pop.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); }
    });
    wrap.addEventListener('focusout', function (e) {
      if (!pop.hidden && e.relatedTarget && !wrap.contains(e.relatedTarget)) close(false);
    });
    // The hidden field skips the browser's "required" check, so do it here.
    if (input.required && input.form) {
      input.form.addEventListener('submit', function (e) {
        if (input.value) return;
        e.preventDefault();
        field.classList.add('is-invalid');
        field.focus();
        open();
      });
      input.addEventListener('change', function () { field.classList.remove('is-invalid'); });
    }
    label();
  }

  // Time fields with a step (e.g. 5 minutes) get the picker on every device:
  // phone time pickers ignore the step.
  document.querySelectorAll('input[type="time"][step]').forEach(enhanceTime);
  document.addEventListener('mousedown', function (e) {
    var t = openDropdown && openDropdown.wrap.classList.contains('tp') ? openDropdown : null;
    if (t && !t.wrap.contains(e.target)) t.close();
  });
  document.addEventListener('scroll', function (e) {
    var t = openDropdown && openDropdown.wrap.classList.contains('tp') ? openDropdown : null;
    if (t && !(e.target.closest && e.target.closest('.tp-pop'))) t.close();
  }, true);

  if (!window.matchMedia('(pointer: coarse)').matches) {
    document.querySelectorAll('input[type="date"]').forEach(enhanceDate);
    document.querySelectorAll('select').forEach(enhanceSelect);
    document.addEventListener('mousedown', function (e) {
      if (openDropdown && !openDropdown.wrap.contains(e.target)) openDropdown.close();
    });
    window.addEventListener('resize', function () { if (openDropdown) openDropdown.close(); });
    document.addEventListener('scroll', function (e) {
      if (openDropdown && !(e.target.closest && e.target.closest('.dd-list, .dp-pop'))) openDropdown.close();
    }, true);
    document.addEventListener('close', function () { if (openDropdown) openDropdown.close(); }, true); // a dialog closed
  }

  // ---------- website requests inbox (dashboard bell) ----------
  document.querySelectorAll('[data-inbox]').forEach(function (box) {
    var endpoint = box.dataset.inbox;
    var bell = box.querySelector('.inbox-bell');
    var badge = box.querySelector('.inbox-badge');
    var pop = box.querySelector('.inbox-pop');
    var content = box.querySelector('.inbox-content');
    var csrf = (document.querySelector('input[name="_csrf"]') || {}).value || '';
    var baseLabel = 'Website requests';

    function setUnread(n) {
      n = +n || 0;
      badge.hidden = n === 0;
      badge.textContent = n > 9 ? '9+' : n;
      bell.setAttribute('aria-label', baseLabel + (n ? ' (' + n + ' new)' : ''));
      bell.classList.toggle('has-new', n > 0);
    }
    function load(refresh) {
      return fetch(endpoint + (refresh ? '?refresh=1' : ''), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          setUnread(data.unread);
          if (!pop.hidden || refresh) {
            content.innerHTML = data.html;
            content.querySelectorAll('[data-back]').forEach(function (i) { i.value = location.pathname + location.search; });
          }
          return data;
        })
        .catch(function () {
          if (!pop.hidden) content.innerHTML = '<p class="inbox-note inbox-note-error">Could not load requests. Check that WellDent is running.</p>';
        });
    }
    function open() {
      if (openDropdown) openDropdown.close();
      pop.hidden = false;
      bell.setAttribute('aria-expanded', 'true');
      load(false);
    }
    function close() {
      pop.hidden = true;
      bell.setAttribute('aria-expanded', 'false');
    }

    bell.addEventListener('click', function () { pop.hidden ? open() : close(); });
    box.querySelector('[data-inbox-refresh]').addEventListener('click', function () {
      content.innerHTML = '<p class="inbox-empty">Checking the website…</p>';
      load(true);
    });
    document.addEventListener('mousedown', function (e) { if (!pop.hidden && !box.contains(e.target)) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !pop.hidden) { close(); bell.focus(); } });

    // Expanding a request shows its details and marks it as opened.
    content.addEventListener('click', function (e) {
      var row = e.target.closest('.inbox-row');
      if (!row) return;
      var item = row.closest('.inbox-item');
      var body = item.querySelector('.inbox-body');
      var show = body.hidden;
      body.hidden = !show;
      row.setAttribute('aria-expanded', String(show));
      item.classList.toggle('is-open', show);
      if (show && item.classList.contains('is-unread')) {
        item.classList.remove('is-unread');
        var token = (content.querySelector('input[name="_csrf"]') || {}).value || csrf;
        var form = new FormData();
        form.append('_csrf', token);
        form.append('action', 'open');
        form.append('id', item.dataset.id);
        fetch(endpoint, { method: 'POST', body: form, credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (data) { setUnread(data.unread); })
          .catch(function () {});
      }
    });

    // Check the website now, then every minute while the dashboard is open.
    load(false);
    setInterval(function () { if (!document.hidden) load(false); }, 60000);
  });

  // "Show N more" button under a table: reveals the hidden rows above it.
  document.querySelectorAll('.activity-more button[aria-controls]').forEach(function (btn) {
    var rows = document.getElementById(btn.getAttribute('aria-controls'));
    if (!rows) return;
    btn.addEventListener('click', function () {
      var show = rows.hidden;
      rows.hidden = !show;
      btn.setAttribute('aria-expanded', String(show));
      btn.textContent = show ? btn.dataset.less : btn.dataset.more;
      if (!show) btn.closest('.card').scrollIntoView({ block: 'nearest' });
    });
  });

  // Fields pre-filled with "N/A": clicking in selects it, so typing replaces it.
  document.addEventListener('focusin', function (e) {
    var el = e.target;
    if (el.matches && el.matches('input[type="text"], input[type="tel"]') && el.value === 'N/A') {
      setTimeout(function () { el.select(); }, 0);
    }
  });

  // Collapsed sections marked data-print-open still print in full.
  window.addEventListener('beforeprint', function () {
    document.querySelectorAll('details[data-print-open]').forEach(function (d) { d.open = true; });
  });

  // ?open=dialogId opens that dialog on load (used by dashboard quick actions).
  var auto = new URLSearchParams(location.search).get('open');
  if (auto && /^[\w-]+$/.test(auto)) openDialog('#' + auto);

  // ---------- theme (System → Dark → Light), stored per device ----------
  var THEME_KEY = 'welldent-theme';
  var systemDark = window.matchMedia('(prefers-color-scheme: dark)');
  function savedTheme() {
    try { return localStorage.getItem(THEME_KEY) || 'system'; } catch (err) { return 'system'; }
  }
  function applyTheme(pref) {
    var dark = pref === 'dark' || (pref === 'system' && systemDark.matches);
    document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
    var label = document.querySelector('[data-theme-label]');
    if (label) label.textContent = pref.charAt(0).toUpperCase() + pref.slice(1);
  }
  var reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  var themeFadeTimer;
  function switchTheme(pref) {
    // Briefly enable colour transitions everywhere so the switch cross-fades instead of flashing.
    var root = document.documentElement;
    root.classList.add('theme-switching');
    applyTheme(pref);
    clearTimeout(themeFadeTimer);
    themeFadeTimer = setTimeout(function () { root.classList.remove('theme-switching'); }, 350);
  }
  var themePref = savedTheme();
  applyTheme(themePref);
  systemDark.addEventListener('change', function () { switchTheme(themePref); });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('[data-theme-toggle]')) return;
    themePref = { system: 'dark', dark: 'light', light: 'system' }[themePref] || 'system';
    try { localStorage.setItem(THEME_KEY, themePref); } catch (err) { /* private mode: applies to this page only */ }
    switchTheme(themePref);
  });

  // ---------- collapsible sidebar (icons only), stored per device ----------
  var sideToggle = document.querySelector('[data-sidebar-toggle]');
  function syncSideToggle() {
    if (!sideToggle) return;
    var collapsed = document.documentElement.getAttribute('data-sidebar') === 'collapsed';
    var label = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
    sideToggle.setAttribute('aria-label', label);
    sideToggle.setAttribute('title', label);
    sideToggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
  }
  syncSideToggle();
  if (sideToggle) {
    // Choreographed so nothing snaps: collapsing fades the labels out, then narrows the sidebar;
    // expanding widens it first, then fades the labels back in. Timings match the CSS (.15s / .28s).
    var FADE_MS = 150, RESIZE_MS = 280, sideTimers = [];
    sideToggle.addEventListener('click', function () {
      var root = document.documentElement;
      var collapse = root.getAttribute('data-sidebar') !== 'collapsed';
      var setCollapsed = function () {
        if (collapse) root.setAttribute('data-sidebar', 'collapsed'); else root.removeAttribute('data-sidebar');
        syncSideToggle();
      };
      try { localStorage.setItem('welldent-sidebar', collapse ? 'collapsed' : 'expanded'); } catch (err) { /* this page only */ }
      sideTimers.forEach(clearTimeout);
      sideTimers = [];
      if (reduceMotion.matches) {
        root.removeAttribute('data-sidebar-fade');
        setCollapsed();
        return;
      }
      root.setAttribute('data-sidebar-fade', '');
      var unfade = function () { root.removeAttribute('data-sidebar-fade'); };
      if (collapse) {
        sideTimers.push(setTimeout(setCollapsed, FADE_MS));
        sideTimers.push(setTimeout(unfade, FADE_MS + RESIZE_MS));
      } else {
        setCollapsed();
        sideTimers.push(setTimeout(unfade, RESIZE_MS));
      }
    });
  }

  // ---------- dental chart ----------
  var chart = document.querySelector('[data-dental-chart]');
  if (chart) {
    var history = JSON.parse(document.getElementById('tooth-history').textContent || '{}');
    var dlg = document.getElementById('tooth-dialog');
    var labels = JSON.parse(chart.getAttribute('data-labels'));

    function openTooth(g) {
      var no = g.getAttribute('data-tooth');
      var logs = history[no] || [];
      dlg.querySelector('[name="tooth_no"]').value = no;
      dlg.querySelector('[data-text="tooth_title"]').textContent = 'Tooth ' + no + ' · ' + g.getAttribute('data-name');
      // New entries start from the tooth's current status boxes; an uncharted tooth starts as present.
      var charted = g.classList.contains('charted');
      dlg.querySelector('[name="status"]').value = charted ? g.getAttribute('data-status') : '/';
      var treatment = dlg.querySelector('[name="treatment"]');
      if (treatment) treatment.value = g.getAttribute('data-treatment') || '';
      var marked = (g.getAttribute('data-surfaces') || '').split(',');
      dlg.querySelectorAll('input[name="surfaces[]"]').forEach(function (cb) { cb.checked = marked.indexOf(cb.value) !== -1; });
      dlg.querySelector('[name="procedure_name"]').value = '';
      dlg.querySelector('[name="notes"]').value = '';
      resetFee(dlg.querySelector('form')); // otherwise the last tooth's charge carries over
      var list = dlg.querySelector('.history');
      list.innerHTML = '';
      if (!logs.length) {
        list.innerHTML = '<li>No entries yet — this tooth has not been charted.</li>';
      }
      logs.forEach(function (l) {
        var li = document.createElement('li');
        var codes = [l.status, l.treatment].filter(Boolean).map(function (c) { return c + ' ' + (labels[c] || ''); }).join(' + ');
        li.textContent = l.at + ' · ' + (codes || '—') + (l.surfaces ? ' · surfaces ' + l.surfaces.replace(/,/g, '') : '') +
          (l.procedure ? ' · ' + l.procedure : '') + (l.notes ? ' — ' + l.notes : '') + (l.by ? ' (' + l.by + ')' : '');
        list.appendChild(li);
      });
      dlg.showModal();
    }

    chart.addEventListener('click', function (e) {
      var g = e.target.closest('.tooth');
      if (g) openTooth(g);
    });
    chart.addEventListener('keydown', function (e) {
      var g = e.target.closest('.tooth');
      if (g && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openTooth(g); }
    });
  }

  // ---------- patient information record form ----------
  var form = document.querySelector('[data-patient-form]');
  if (form) {
    var val = function (n) { var el = form.elements[n]; return el && el.value ? el.value.trim() : ''; };
    var filled = function (names) { return names.some(function (n) { return val(n) !== ''; }); };
    var all = function (names) { return names.every(function (n) { return val(n) !== ''; }); };
    var answered = function (name) { return !!form.querySelector('input[name="' + name + '"]:checked'); };
    var ageOf = function (iso) {
      var b = parseDate(iso);
      if (!b) return null;
      var now = new Date(), age = now.getFullYear() - b.getFullYear();
      if (now.getMonth() < b.getMonth() || (now.getMonth() === b.getMonth() && now.getDate() < b.getDate())) age--;
      return age >= 0 ? age : null;
    };
    var update = function () {
      // Age follows the birthdate; the guardian section matters for minors; question 9 is for women.
      var age = ageOf(val('birth_date'));
      var ageBox = form.querySelector('[data-age-display]');
      if (ageBox) ageBox.value = age === null ? '' : age;
      var minor = age !== null && age < 18;
      var minorBox = form.querySelector('[data-minor-section]');
      if (minorBox) {
        minorBox.classList.toggle('is-minor', minor);
        minorBox.querySelector('[data-minor-note]').textContent = minor ? '· this patient is under 18, please fill in' : '';
      }
      var female = val('sex') === 'female';
      form.querySelectorAll('[data-women-only]').forEach(function (el) { el.hidden = !female; });
      // "If so…" boxes open when their question is answered Yes.
      form.querySelectorAll('[data-follow-for]').forEach(function (box) {
        var yes = form.querySelector('input[name="' + box.dataset.followFor + '"][value="1"]');
        box.hidden = !(yes && yes.checked);
      });
      var questions = [];
      form.querySelectorAll('li[data-yes-no]' + (female ? ', [data-women-only] [data-yes-no]' : '')).forEach(function (q) { questions.push(q.dataset.yesNo); });
      var state = {
        demographics: all(['last_name', 'first_name', 'birth_date', 'sex', 'phone', 'address']),
        dental: filled(['previous_dentist', 'last_dental_visit', 'dental_history']),
        medical: questions.every(answered),
        consent: form.elements.consent_signed.checked
      };
      Object.keys(state).forEach(function (k) {
        var li = document.querySelector('[data-check="' + k + '"]');
        if (li) li.classList.toggle('done', state[k]);
      });
    };
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();

    // Questions 8 and 12: "N/A" and the other choices rule each other out.
    form.addEventListener('change', function (e) {
      var box = e.target;
      if (box.type !== 'checkbox' || !box.closest('.check-grid') || !box.checked) return;
      var group = box.closest('.check-grid');
      group.querySelectorAll('input[type="checkbox"]').forEach(function (other) {
        if (other !== box && (box.hasAttribute('data-na-option') || other.hasAttribute('data-na-option'))) other.checked = false;
      });
    });
  }
})();
