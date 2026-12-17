jQuery(document).ready(function ($) {

	function logError(siteId, message) {
		var $banner = $('#cca-error-banner-' + siteId);
		var timestamp = new Date().toLocaleTimeString();
		$banner.show().prepend('<div class="cca-error-line"><strong>' + timestamp + ':</strong> ' + message + '</div>');
		// Loud, impossible-to-miss alert as requested - fires once per error.
		window.alert('Client Content Auditor — crawl stopped due to an error:\n\n' + message);
	}

	function runOneBatch(siteId, $btn, $result) {
		$.post(CCA.ajaxUrl, {
			action: 'cca_run_batch',
			nonce: CCA.nonce,
			site_id: siteId
		}).done(function (res) {

			if (!res.success) {
				var msg = (res.data && res.data.message) ? res.data.message : 'Unknown error from server.';
				stopCrawl($btn);
				$result.text('Stopped: ' + msg);
				logError(siteId, msg);
				return;
			}

			var data = res.data;
			$result.text(data.message);

			if (!$btn.data('running')) {
				// Stop was clicked while this request was in flight.
				return;
			}

			if (data.waiting) {
				setTimeout(function () {
					if ($btn.data('running')) runOneBatch(siteId, $btn, $result);
				}, (data.wait_seconds + 1) * 1000);
				return;
			}

			if (data.done) {
				stopCrawl($btn);
				$btn.text('Complete');
				return;
			}

			setTimeout(function () {
				if ($btn.data('running')) runOneBatch(siteId, $btn, $result);
			}, 3000);

		}).fail(function (xhr) {
			var msg = 'Request to jhunb.com failed (network error or server timeout). Check your hosting error logs.';
			stopCrawl($btn);
			$result.text('Stopped: ' + msg);
			logError(siteId, msg);
		});
	}

	function startCrawl($btn, siteId, $result) {
		$btn.data('running', true);
		$btn.text('Stop Crawl').removeClass('button-primary').addClass('button-secondary cca-stop-state');
		$('#cca-error-banner-' + siteId).hide().empty();
		$result.text('Starting…');
		runOneBatch(siteId, $btn, $result);
	}

	function stopCrawl($btn) {
		$btn.data('running', false);
		$btn.text('Start Crawl').removeClass('button-secondary cca-stop-state').addClass('button-primary');
	}

	$('.cca-toggle-crawl').on('click', function () {
		var $btn = $(this);
		var siteId = $btn.data('site-id');
		var $result = $('#cca-batch-result-' + siteId);

		if ($btn.data('running')) {
			stopCrawl($btn);
			$result.text('Stopped by user.');
		} else {
			startCrawl($btn, siteId, $result);
		}
	});
});
