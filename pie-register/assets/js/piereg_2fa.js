/*
	* Two-step verification: QR codes, backup code tools, and the profile section (classes/two_factor.php)
	* Since v3.9.0
*/
(function(){
	'use strict';
	var cfg = window.piereg2fa || {};

	/* Draw the QR code for an otpauth:// link (drawn here, so the secret never goes to an outside service) */
	function drawQr(root){
		var boxes = root.querySelectorAll('.piereg-2fa-qr[data-otpauth]');
		for( var i = 0; i < boxes.length; i++ ){
			var box = boxes[i];
			if( box.getAttribute('data-done') || typeof window.qrcode !== 'function' ){ continue; }
			var qr = window.qrcode(0, 'M');
			qr.addData(box.getAttribute('data-otpauth'));
			qr.make();
			box.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 3, scalable: true });
			box.setAttribute('data-done', '1');
		}
	}

	/* Copy, download and print buttons under a list of backup codes */
	function codeTools(root){
		var lists = root.querySelectorAll('.piereg-2fa-codes');
		for( var i = 0; i < lists.length; i++ ){
			(function(list){
				var tools = list.nextElementSibling;
				if( !tools || !tools.classList.contains('piereg-2fa-codes-tools') || tools.childNodes.length ){ return; }
				var codes = [].map.call(list.querySelectorAll('code'), function(c){ return c.textContent; });
				var text = codes.join('\n') + '\n';
				function btn(label, fn){
					var b = document.createElement('button');
					b.type = 'button';
					b.className = 'piereg-2fa-link';
					b.textContent = label;
					b.addEventListener('click', function(e){ e.preventDefault(); fn(b); });
					tools.appendChild(b);
				}
				btn(cfg.copy || 'Copy', function(b){
					var done = function(){ b.textContent = cfg.copied || 'Copied'; };
					if( navigator.clipboard && window.isSecureContext ){ navigator.clipboard.writeText(text).then(done); return; }
					var t = document.createElement('textarea');
					t.value = text; document.body.appendChild(t); t.select();
					try { document.execCommand('copy'); done(); } catch(err){}
					document.body.removeChild(t);
				});
				btn(cfg.download || 'Download', function(){
					var a = document.createElement('a');
					a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
					a.download = list.getAttribute('data-filename') || 'backup-codes.txt';
					document.body.appendChild(a); a.click(); document.body.removeChild(a);
				});
				btn(cfg.print || 'Print', function(){
					var w = window.open('', '_blank', 'width=420,height=520');
					if( !w ){ return; }
					var pre = w.document.createElement('pre');
					pre.textContent = text;
					pre.style.font = '18px monospace';
					w.document.body.appendChild(pre);
					w.focus(); w.print();
				});
			})(lists[i]);
		}
	}

	function init(root){
		drawQr(root);
		codeTools(root);
	}

	/* ---------------- Login screen ---------------- */
	function initLogin(){
		var form = document.querySelector('.piereg-2fa-form');
		if( !form ){ return; }
		var input = form.querySelector('.piereg-2fa-code');
		if( input ){
			input.setAttribute('inputmode', input.placeholder === '123456' ? 'numeric' : 'text');
			input.setAttribute('required', 'required');
			input.focus();
		}
		/* Only the Verify button needs a code */
		form.addEventListener('click', function(e){
			var b = e.target.closest ? e.target.closest('button[name="piereg_2fa_do"]') : null;
			if( b && input && b.value !== 'verify' && b.value !== 'setup_verify' ){ input.removeAttribute('required'); }
		});
	}

	/* ---------------- Profile section ---------------- */
	function setMessage(box, text, ok){
		var m = box.querySelector('.piereg-2fa-msg');
		if( !m ){ return; }
		m.innerHTML = '';
		if( !text ){ return; }
		var p = document.createElement('p');
		p.className = ok ? 'piereg_message' : 'piereg_login_error';
		p.textContent = text;
		m.appendChild(p);
	}

	function send(box, button){
		var op = button.getAttribute('data-op');
		var ask = { off: cfg.confirmOff, codes: cfg.confirmCodes, reset: cfg.confirmReset }[button.getAttribute('data-confirm')];
		if( ask && !window.confirm(ask) ){ return; }
		var body = new FormData();
		body.append('action', 'piereg_2fa_profile');
		body.append('nonce', cfg.nonce || '');
		body.append('op', op);
		if( box.getAttribute('data-user') ){ body.append('user', box.getAttribute('data-user')); }
		if( button.getAttribute('data-code') ){
			var input = button.parentNode.querySelector('.piereg-2fa-code');
			body.append('code', input ? input.value : '');
		}
		button.disabled = true;
		box.classList.add('is-busy');
		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
			.then(function(r){ return r.json(); })
			.then(function(res){
				box.classList.remove('is-busy');
				button.disabled = false;
				if( res && res.success && res.data && res.data.html ){
					var wrap = document.createElement('div');
					wrap.innerHTML = res.data.html;
					var fresh = wrap.firstElementChild;
					box.parentNode.replaceChild(fresh, box);
					if( res.data.message ){ setMessage(fresh, res.data.message, true); }
					init(fresh);
					var next = fresh.querySelector('.piereg-2fa-confirm .piereg-2fa-code');
					if( next ){ next.focus(); }
					return;
				}
				setMessage(box, (res && res.data && res.data.message) || cfg.failed, false);
			})
			.catch(function(){
				box.classList.remove('is-busy');
				button.disabled = false;
				setMessage(box, cfg.failed, false);
			});
	}

	function initProfile(){
		document.addEventListener('click', function(e){
			var b = e.target.closest ? e.target.closest('.piereg-2fa-act') : null;
			if( !b ){ return; }
			var box = b.closest('.piereg-2fa-profile');
			if( !box ){ return; }
			e.preventDefault();
			send(box, b);
		});
		/* Enter in a code box confirms it (and must not submit the surrounding wp-admin profile form) */
		document.addEventListener('keydown', function(e){
			if( e.key !== 'Enter' || !e.target.classList || !e.target.classList.contains('piereg-2fa-code') ){ return; }
			var row = e.target.closest('.piereg-2fa-confirm');
			if( !row ){ return; }
			e.preventDefault();
			var b = row.querySelector('[data-code]');
			if( b ){ b.click(); }
		});
	}

	/* App and e-mail code boxes take digits only, at most 6 ("123 456" pasted from an app becomes 123456) */
	function isDigitBox(el){
		return el && el.classList && el.classList.contains('piereg-2fa-code') && el.getAttribute('inputmode') === 'numeric';
	}
	/* On the login screen a complete 6-digit code is sent at once, as if Verify was clicked (once only) */
	function autoSubmit(el){
		var form = el.closest ? el.closest('.piereg-2fa-form') : null;
		if( !form || el.value.length !== 6 || form.getAttribute('data-sent') ){ return; }
		var b = form.querySelector('button[name="piereg_2fa_do"][value="verify"], button[name="piereg_2fa_do"][value="setup_verify"]');
		if( !b ){ return; }
		form.setAttribute('data-sent', '1');
		b.click();
	}
	function initDigits(){
		document.addEventListener('input', function(e){
			if( !isDigitBox(e.target) ){ return; }
			var v = e.target.value.replace(/\D/g, '').slice(0, 6);
			if( v !== e.target.value ){ e.target.value = v; }
			autoSubmit(e.target);
		});
		/* Cleaned before the box's maxlength would cut "123 456" to "123 45" */
		document.addEventListener('paste', function(e){
			var el = e.target;
			if( !isDigitBox(el) || !e.clipboardData ){ return; }
			e.preventDefault();
			var start = el.selectionStart || 0, end = el.selectionEnd || 0;
			el.value = ( el.value.slice(0, start) + e.clipboardData.getData('text') + el.value.slice(end) ).replace(/\D/g, '').slice(0, 6);
			autoSubmit(el);
		});
	}

	function ready(){
		initDigits();
		init(document);
		initLogin();
		initProfile();
	}
	if( document.readyState === 'loading' ){ document.addEventListener('DOMContentLoaded', ready); } else { ready(); }
})();
