var time_interval = null;
var check_payment_interval = null;
const ORDER_STATUS = {
	'pending': 0,
	'paid': 1,
	'under_paid': 2,
	'over_paid': 3,
	'expired': 4,
	'cancelled': 5,
}
$(document).ready(function () {

	$(".copyToClipboard").click(function () {
		$(".cr-plugin-copy").fadeIn(1000).delay(1500).fadeOut(1000);
		var value = $(this).attr('data-copy-detail');
		var $temp = $("<input>");
		$("body").append($temp);
		$temp.val(value).select();
		document.execCommand("copy");
		$temp.remove();
	});
	$(document).on('click', '#order-status-alert .close', function () {
		$(this).closest('#order-status-alert').remove();
	});
	time_interval = setInterval(dateTimer, 1000);
	check_payment_history();
	check_payment_interval = setInterval(check_payment_history, 10000);

});

function dateDiff(date, now_time) {
	var d2 = parseUTCDate(now_time);
	var d1 = parseUTCDate(date);
	var date_diff = d2 - d1;
	var years = Math.floor((date_diff) / 1000 / 60 / 60 / 24 / 30 / 12);
	if (years > 0)
		return years + " year(s) ago";
	var months = Math.floor((date_diff) / 1000 / 60 / 60 / 24 / 30);
	if (months > 0)
		return months + " month(s) ago";
	var days = Math.floor((date_diff) / 1000 / 60 / 60 / 24);
	if (days > 0)
		return days + " day(s) ago";
	var hours = Math.floor((date_diff) / 1000 / 60 / 60);
	if (hours > 0)
		return hours + " hour(s) ago";
	var minutes = Math.floor((date_diff) / 1000 / 60);
	if (minutes > 0)
		return minutes + " minute(s) ago";
	var seconds = Math.floor((date_diff) / 1000);
	if (seconds > 0)
		return seconds + " second(s) ago";

	return 'A moment ago';
}
var hasPendingTransaction = false;
function dateTimer() {
	if ($("#expire_on").val() != '') {
		var current = getUTCTime();
		var expire = parseUTCDate($("#expire_on").val());
		if (isNaN(expire)) {
			return;
		}
		var date_diff = expire - current;
		if (date_diff <= 0) {
			clearInterval(time_interval);
			time_interval = null;
			if (hasPendingTransaction) {
				$("#ehours").html('00');
				$("#eminutes").html('00');
				$("#eseconds").html('00');
				return;
			}
			clearInterval(check_payment_interval);
			var enc_order_id = $("#enc_order_id").val();
			funExpire(enc_order_id);
			return;
		} else {
			var hours = Math.floor(date_diff / (1000 * 60 * 60));
			var minutes = Math.floor((date_diff % (1000 * 60 * 60)) / (1000 * 60));
			var seconds = Math.floor((date_diff % (1000 * 60)) / 1000);
			$("#ehours").html(('0' + hours).slice(-3));
			$("#eminutes").html(('0' + minutes).slice(-2));
			$("#eseconds").html(('0' + seconds).slice(-2));
		}
	}
}


function check_payment_history() {
	var address = $('#address').val();
	var enc_order_id = $('#enc_order_id').val();
	var nonce = $('#nonce').val();
	$.ajax({
		url: 'index.php?route=extension/coinremitter/module/coinremitter_invoice|check_payment',
		type: 'post',
		dataType: 'json',
		data: { address: address, enc_order_id: enc_order_id, nonce: nonce },
		success: function (res) {
			if (res && res.flag == 1 && res.data) {
				var res_data = res.data;
				var enc_order_id = res_data.enc_order_id;
				$("#paid-amt").text(res_data.paid_amount + " " + res_data.coin_symbol);
				$("#pending-amt").text(res_data.pending_amount + " " + res_data.coin_symbol);
				if (res_data.status_code == ORDER_STATUS.paid || res_data.status_code == ORDER_STATUS.over_paid) {
					clearInterval(check_payment_interval);
					clearInterval(time_interval);
					time_interval = null;
					window.location.replace("index.php?route=extension/coinremitter/module/coinremitter_invoice|success&order_id=" + enc_order_id + "&nonce=" + encodeURIComponent(res_data.nonce));
				} else {
					if (res_data.status_code == ORDER_STATUS.expired) {
						clearInterval(check_payment_interval);
						clearInterval(time_interval);
						time_interval = null;
						funExpire(enc_order_id);
					} else if (res_data.status_code == ORDER_STATUS.cancelled) {
						clearInterval(check_payment_interval);
						clearInterval(time_interval);
						time_interval = null;
						$("#expire_on").val('');
						$("#paymentStatus").empty();
						$("#timerStatus").html("<span>Payment Status : " + escapeHtml(res_data.status) + "</span>");
						showOrderStatusAlert(res_data.status);
					} else { // for pending and underpaid
						var hasTxs = res_data.transactions && Object.keys(res_data.transactions).length > 0;
						var hasPendingTx = false;
						if (hasTxs) {
							for (const key in res_data.transactions) {
								if (Object.prototype.hasOwnProperty.call(res_data.transactions, key) && Number(res_data.transactions[key].status_code || 0) === 0) {
									hasPendingTx = true;
									break;
								}
							}
						}
						hasPendingTransaction = hasPendingTx;

						if (!hasPendingTx && res_data.expire_on) {
							if (res_data.status_code == ORDER_STATUS.pending && !hasTxs) {
								$("#paymentStatus").html("<span style='margin-top: 5px;'>Awaiting Payment</span><div></div>");
							} else {
								$("#paymentStatus").html("<span>Payment Status : " + escapeHtml(res_data.status) + "</span>");
							}

							$("#expire_on").val(res_data.expire_on);
							if ($("#ehours").length === 0) {
								$("#timerStatus").html('<ul><li><span id="ehours">00</span></li><li><span id="eminutes">00</span></li><li><span id="eseconds">00</span></li></ul>');
							}
							if (time_interval === null) {
								time_interval = setInterval(dateTimer, 1000);
							}
							dateTimer();
						} else {
							clearInterval(time_interval);
							time_interval = null;
							$("#expire_on").val('');
							$("#paymentStatus").empty();
							$("#timerStatus").html("<span>Payment Status : " + escapeHtml(res_data.status) + "</span>");
						}
					}

				}
				var paymenthistory = '<div class="cr-plugin-history-box">' +
					'<div class="cr-plugin-history">' +
					'<div class="cr-plugin-history-des" style="text-align: center;">' +
					'<p>No Payment Found</p>' +
					'</div>' +
					'</div>' +
					'</div>';
				var payment_data = res_data.transactions;

				if (payment_data && Object.keys(payment_data).length > 0) {
					paymenthistory = '';
					for (const key in payment_data) {
						if (Object.prototype.hasOwnProperty.call(payment_data, key)) {
							const payment = payment_data[key];
							var confirmations = '<div class="cr-plugin-history-ico" style="background-color: #f3a638;" title="' + escapeHtml(payment.confirmations) + ' confirmation(s)">' +
								'<i class="fa fa-exclamation"></i>' +
								'</div>';
							if (payment.status_code == 1) {
								confirmations = '<div class="cr-plugin-history-ico" title="Payment Confirmed">' +
									'<i class="fa fa-check"></i>' +
									'</div>';
							}

							var txidShort = payment.txid ? String(payment.txid).slice(0, 16) : '';
							paymenthistory += '<div class="cr-plugin-history-box">' +
								'<div class="cr-plugin-history">' + confirmations +
								'<div class="cr-plugin-history-des">' +
								'<span>' +
								'<a href="' + safeExplorerUrl(payment.explorer_url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(txidShort) + '...</a>' +
								'</span>' +
								'<p>' + escapeHtml(payment.amount) + ' ' + escapeHtml(res_data.coin_symbol) + '</p>' +
								'</div>' +
								'<div class="cr-plugin-history-date">' +
								'<span title="' + escapeHtml(payment.date) + ' (UTC)">' + escapeHtml(dateDiff(payment.date, res_data.now_time)) + '</span>' +
								'</div>' +
								'</div>' +
								'</div>';
						}
					}
				}
				$("#cr-plugin-history-list").html(paymenthistory);
			} else {
				clearInterval(check_payment_interval);
				clearInterval(time_interval);
			}
		},
		error: function (xhr, status, error) {
			console.error('Payment check failed:', status, error);
		}
	});
}

function funExpire(enc_order_id) {
	var nonce = $('#nonce').val();
	window.location.replace("index.php?route=extension/coinremitter/module/coinremitter_invoice|expired&order_id=" + enc_order_id + "&nonce=" + encodeURIComponent(nonce));
}


function getUTCTime() {
	return Date.now();
}

function parseUTCDate(dateStr) {
	if (!dateStr || typeof dateStr !== 'string') {
		return NaN;
	}
	var cleaned = dateStr.trim();
	if (cleaned === '') {
		return NaN;
	}
	// If the string already specifies a timezone, parse as-is; otherwise treat as UTC
	if (/(?:Z|[+-]\d{2}:?\d{2}|\bUTC\b|\bGMT\b)$/i.test(cleaned)) {
		return Date.parse(cleaned);
	}
	return Date.parse(cleaned + ' UTC');
}

function showOrderStatusAlert(status) {
	var safeStatus = escapeHtml(status);
	var alertHtml = '<div id="order-status-alert" class="alert alert-warning alert-dismissible">' +
		'Your order status <b>' + safeStatus + '</b> ' +
		'<button type="button" class="close" data-dismiss="alert" style="position: absolute; right: 0;">×</button>' +
		'</div>';
	if ($('#order-status-alert').length) {
		$('#order-status-alert').html('Your order status <b>' + safeStatus + '</b> <button type="button" class="close" data-dismiss="alert" style="position: absolute; right: 0;">×</button>');
	} else {
		$('.entry-content').prepend(alertHtml);
	}
}

function escapeHtml(value) {
	if (value === null || value === undefined) {
		return '';
	}
	return String(value)
		.replace(/&/g, '&amp;')
		.replace(/</g, '&lt;')
		.replace(/>/g, '&gt;')
		.replace(/"/g, '&quot;')
		.replace(/'/g, '&#39;');
}

function safeExplorerUrl(url) {
	if (!url || typeof url !== 'string') {
		return '#';
	}
	var trimmed = url.trim();
	if (!/^https?:\/\//i.test(trimmed)) {
		return '#';
	}
	return escapeHtml(trimmed);
}

