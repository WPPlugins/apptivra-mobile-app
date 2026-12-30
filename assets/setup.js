/* AppTivra → Setup: shows what is done (asked from apptivra.com through admin-ajax) and runs the steps' buttons. */
(function () {
	'use strict';
	var cfg = window.apptivraSetup;
	var root = document.querySelector('.aps');
	var list = root && root.querySelector('.aps-steps');
	if (!cfg || !list) { return; }
	var T = cfg.text;
	var form = root.querySelector('.aps-look');
	var icon = null; // {data, from}: a newly chosen picture, not saved yet
	var opened = 0; // the step we opened last
	var dirty = false; // the owner is typing in step 2: don't overwrite it
	var timer = null;
	var busy = false;
	var state = null;

	function $(sel) { return root.querySelector(sel); }
	function text(name, value) { $('[data-text="' + name + '"]').textContent = value || ''; }
	function date(iso) { return iso ? new Date(iso).toLocaleDateString() : ''; }

	function error(message) {
		$('.aps-error').hidden = !message;
		$('.aps-error p').textContent = message || '';
		if (message) { $('.aps-error').scrollIntoView({ block: 'nearest' }); }
	}

	function call(what, fields) {
		var body = new FormData();
		body.append('action', 'apptivra_setup');
		body.append('nonce', cfg.nonce);
		body.append('do', what);
		Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
		return fetch(cfg.ajax, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.catch(function () { throw new Error(T.failed); })
			.then(function (r) {
				if (!r || !r.status) { throw new Error((r && r.error) || T.failed); }
				draw(r);
				return r;
			});
	}

	function run(button, what, fields) {
		if (busy) { return Promise.resolve(null); }
		busy = true;
		button.disabled = true;
		error('');
		return call(what, fields)
			.catch(function (e) { error(e.message); return null; })
			.then(function (r) { busy = false; button.disabled = false; return r; });
	}

	function preview() {
		$('.aps-app span').textContent = form.elements.name.value;
		$('.aps-topbar').style.background = form.elements.color.value;
	}

	function showIcon(src) {
		var img = $('.aps-app img');
		img.src = src;
		img.hidden = false;
		$('.aps-app i').hidden = true;
	}

	/* The QR code comes as rows of 0 and 1; drawn here, so no other service sees the link. */
	function qr(rows) {
		var box = $('.aps-qr');
		box.textContent = '';
		if (!rows) { return; }
		var NS = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(NS, 'svg');
		var path = document.createElementNS(NS, 'path');
		var d = '';
		rows.forEach(function (row, y) {
			for (var x = 0; x < row.length; x++) { if (row[x] === '1') { d += 'M' + x + ' ' + y + 'h1v1h-1z'; } }
		});
		svg.setAttribute('viewBox', '0 0 ' + rows.length + ' ' + rows.length);
		svg.setAttribute('shape-rendering', 'crispEdges');
		path.setAttribute('d', d);
		svg.appendChild(path);
		box.appendChild(svg);
	}

	function draw(r) {
		var s = r.status;
		var p = r.progress;
		var first = !state;
		state = s;
		$('.aps-loading').hidden = true;
		list.hidden = false;

		var total = p.steps.length;
		text('progress', p.next > total ? T.allDone : T.progress.replace('%1$d', p.next).replace('%2$d', total));
		$('.aps-head .aps-bar i').style.width = (p.steps.filter(Boolean).length * 100 / total) + '%';
		p.steps.forEach(function (done, i) {
			var el = $('[data-step="' + (i + 1) + '"]');
			el.classList.toggle('is-done', done);
			el.querySelector('.aps-num').textContent = done ? '✓' : String(i + 1);
		});
		if (first || p.next !== opened) {
			opened = p.next;
			var now = Math.min(p.next, total);
			list.querySelectorAll('.aps-step').forEach(function (el) {
				var n = Number(el.dataset.step);
				// The test app's QR code stays open next to the last step.
				el.open = n === now || (n === 4 && p.next === total);
			});
		}

		if (!dirty) {
			form.elements.name.value = s.app.name;
			form.elements.color.value = s.look.color || cfg.color;
			if (s.look.icon) { text('icon', T.iconSaved); }
			preview();
		}

		var b = s.build;
		var free = b.credits === null;
		var show = {
			'need-look': !s.look.done,
			'build-running': b.state === 'running',
			'build-ready': b.state === 'ready',
			'build-failed': b.state === 'failed',
			'small-icon': !!s.look.iconFrom,
			'need-plan': !s.plan.storeBuilds && !s.plan.managed,
			'need-agency': !s.plan.storeBuilds && s.plan.managed
		};
		var can = s.look.done && (b.state === 'none' || b.state === 'failed');
		show['build-start'] = can && (free || b.credits > 0);
		show.confirm = can && !show['build-start'] && s.email.confirm;
		show['no-credits'] = can && !show['build-start'] && !s.email.confirm;
		root.querySelectorAll('[data-show]').forEach(function (el) { el.hidden = !show[el.dataset.show]; });
		root.querySelectorAll('[data-hide="managed"]').forEach(function (el) { if (s.plan.managed) { el.hidden = true; } });
		text('email', s.email.address);
		text('credits', free ? '' : T.credits.replace('%d', b.credits));
		text('started', b.startedAt ? T.minutes.replace('%d', Math.max(0, Math.round((Date.now() - new Date(b.startedAt)) / 60000))) : '');
		var link = $('[data-href="download"]');
		if (/^https?:\/\//.test(b.url || '')) { link.href = b.url; }
		qr(b.qr);

		var plan = s.plan;
		text('plan', plan.status === 'trial' ? T.trial.replace('%s', date(plan.until))
			: plan.status === 'paid' ? T.paid.replace('%1$s', plan.name || T.planOwn).replace('%2$s', date(plan.until))
			: plan.status === 'expired' ? T.expired : '');

		// While a build runs or an email waits, look again by itself.
		clearTimeout(timer);
		if (b.state === 'running' || show.confirm) { timer = setTimeout(refresh, b.state === 'running' ? 30000 : 15000); }
	}

	function refresh() {
		if (busy || document.hidden) { return; } // coming back to the tab asks again
		call('status').then(function () { error(''); }).catch(function (e) {
			$('.aps-loading').hidden = true;
			error(e.message);
			timer = setTimeout(refresh, 60000);
		});
	}

	/* Any picture → a square 1024 px PNG (or a JPG when that is too big): cut from the middle, enlarged when small. */
	function useIcon(url, quiet) {
		var img = new Image();
		img.crossOrigin = 'anonymous';
		img.onload = function () {
			var side = Math.min(img.naturalWidth, img.naturalHeight);
			if (!side) { if (!quiet) { error(T.noPicture); } return; }
			var c = document.createElement('canvas');
			c.width = c.height = 1024;
			var ctx = c.getContext('2d');
			ctx.imageSmoothingQuality = 'high';
			var out;
			try {
				ctx.drawImage(img, (img.naturalWidth - side) / 2, (img.naturalHeight - side) / 2, side, side, 0, 0, 1024, 1024);
				out = c.toDataURL('image/png');
				if (out.length > 1500000) {
					ctx.globalCompositeOperation = 'destination-over';
					ctx.fillStyle = '#ffffff';
					ctx.fillRect(0, 0, 1024, 1024);
					out = c.toDataURL('image/jpeg', 0.92);
				}
			} catch (e) {
				if (!quiet) { error(T.noPicture); }
				return;
			}
			icon = { data: out.split(',')[1], from: side };
			error('');
			showIcon(out);
			text('icon', side < 1024 ? T.small.replace('%s', side + ' × ' + side) : '');
		};
		img.onerror = function () { if (!quiet) { error(T.noPicture); } };
		img.src = url;
	}

	var frame = null;
	function pickIcon() {
		if (!frame) {
			frame = window.wp.media({ title: T.pick, button: { text: T.use }, library: { type: 'image' }, multiple: false });
			frame.on('select', function () {
				dirty = true;
				useIcon(frame.state().get('selection').first().toJSON().url, false);
			});
		}
		frame.open();
	}

	form.addEventListener('input', function () { dirty = true; preview(); });
	form.addEventListener('submit', function (e) {
		e.preventDefault();
		if (!icon && !(state && state.look.icon)) { error(T.pick); return; }
		var fields = { name: form.elements.name.value, color: form.elements.color.value };
		if (icon) { fields.icon = icon.data; fields.icon_from = icon.from; }
		dirty = false;
		run(form.querySelector('[type="submit"]'), 'save', fields).then(function (r) {
			if (r) { icon = null; } else { dirty = true; }
		});
	});

	root.addEventListener('click', function (e) {
		var b = e.target.closest('[data-do]');
		if (!b) { return; }
		if (b.dataset.do === 'icon') { pickIcon(); return; }
		run(b, b.dataset.do).then(function (r) {
			if (r && b.dataset.do === 'resend') { text('resend', T.sent); }
		});
	});
	document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });

	call('open').then(function (r) {
		var saved = r.status.look.iconData;
		if (saved && !icon && /^data:image\/(png|jpeg);base64,/.test(saved)) { showIcon(saved); }
		if (!r.status.look.icon && cfg.siteIcon) { useIcon(cfg.siteIcon, true); }
	}).catch(function (e) { $('.aps-loading').hidden = true; error(e.message); });
}());
