( function( $ ) {
	'use strict';

	$( function() {
		var config = window.pawaVerifyEmailTools || {};
		var $form = $( '#pawaverify-settings-form' );
		var $previewSubject = $( '#pawaverify_email_preview_subject' );
		var $previewStatus = $( '#pawaverify_email_preview_status' );
		var $previewBody = $( '#pawaverify_email_preview_body' );
		var $testButton = $( '#pawaverify_send_test_email' );
		var $testResult = $( '#pawaverify_test_email_result' );
		var previewTimer;
		var previewRequest;

		if ( ! $form.length || ! config.ajaxUrl || ! config.nonce || ! config.optionName ) {
			return;
		}

		function settingSelector( setting ) {
			return '#pawaverify-settings-form input[name="' + config.optionName + '[' + setting + ']"]';
		}

		function currentSettings() {
			return {
				send_email: $( settingSelector( 'send_email' ) ).is( ':checked' ) ? 1 : 0,
				send_approval_email: $( settingSelector( 'send_approval_email' ) ).is( ':checked' ) ? 1 : 0,
				require_reason: $( settingSelector( 'require_reason' ) ).is( ':checked' ) ? 1 : 0,
				email_subject: $( '#pawaverify_email_subject' ).val(),
				email_message: $( '#pawaverify_email_message' ).val(),
				resubmission_instructions: $( '#pawaverify_resubmission_instructions' ).val(),
				approval_email_subject: $( '#pawaverify_approval_email_subject' ).val(),
				approval_email_message: $( '#pawaverify_approval_email_message' ).val()
			};
		}

		function getTemplateType() {
			return $( '#pawaverify_test_email_type' ).val();
		}

		function refreshPreview() {
			if ( previewRequest ) {
				previewRequest.abort();
			}

			$previewStatus.text( config.messages.updatingPreview );
			previewRequest = $.post( config.ajaxUrl, {
				action: 'pawaverify_preview_email',
				nonce: config.nonce,
				template_type: getTemplateType(),
				settings: currentSettings()
			} ).done( function( response ) {
				if ( ! response.success ) {
					$previewStatus.text( response.data && response.data.message ? response.data.message : config.messages.previewFailed );
					return;
				}

				$previewSubject.text( response.data.subject );
				$previewBody.html( response.data.body );
				$previewStatus.text( '' );
			} ).fail( function( xhr, status ) {
				if ( 'abort' !== status ) {
					$previewStatus.text( config.messages.previewFailed );
				}
			} );
		}

		function queuePreview() {
			window.clearTimeout( previewTimer );
			previewTimer = window.setTimeout( refreshPreview, 350 );
		}

		$form.on( 'input change', '#pawaverify_email_subject, #pawaverify_email_message, #pawaverify_resubmission_instructions, #pawaverify_approval_email_subject, #pawaverify_approval_email_message, #pawaverify_test_email_type', queuePreview );

		$testButton.on( 'click', function() {
			$testButton.prop( 'disabled', true );
			$testResult.text( config.messages.sendingTestEmail );

			$.post( config.ajaxUrl, {
				action: 'pawaverify_send_test_email',
				nonce: config.nonce,
				recipient: $( '#pawaverify_test_email_recipient' ).val(),
				template_type: getTemplateType(),
				settings: currentSettings()
			} ).done( function( response ) {
				$testResult.text( response.data && response.data.message ? response.data.message : config.messages.testEmailRequestFinished );
			} ).fail( function( xhr ) {
				var response = xhr.responseJSON;
				$testResult.text( response && response.data && response.data.message ? response.data.message : config.messages.testEmailFailed );
			} ).always( function() {
				$testButton.prop( 'disabled', false );
			} );
		} );

		refreshPreview();
	} );
}( jQuery ) );
