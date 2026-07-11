<?php
/**
 * Plugin Name: PawaVerify
 * Plugin URI: https://pawatek.com/pawaverify
 * Description: Manage verification requests for Verified Member for BuddyPress, including approval and decline emails, decision reasons, and audit details.
 * Version: 1.3.4
 * Author: Emeka Kalu
 * Author URI: https://linkedin.com/in/emeka-c-kalu
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: buddypress, bp-verified-member
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: pawaverify
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PawaVerify_Verification_Requests {
	const META_KEY                       = 'bp_verified_member_verification_request';
	const DECLINE_REASON_META_KEY        = 'pawaverify_decline_reason';
	const DECLINED_AT_META_KEY           = 'pawaverify_declined_at';
	const DECLINED_BY_META_KEY           = 'pawaverify_declined_by';
	const DECLINE_LOG_META_KEY           = 'pawaverify_decline_log';
	const APPROVED_AT_META_KEY           = 'pawaverify_approved_at';
	const APPROVED_BY_META_KEY           = 'pawaverify_approved_by';
	const APPROVAL_EMAIL_STATUS_META_KEY = 'pawaverify_approval_email_status';
	const STATUS_PENDING                 = 'pending';
	const STATUS_DECLINED                = 'declined';
	const STATUS_APPROVED                = 'approved';
	const ACTION_DECLINE                 = 'pawaverify_decline_verification_request';
	const BULK_ACTION_DECLINE            = 'pawaverify_decline_verification_requests';
	const CAPABILITY                     = 'edit_users';
	const DECLINE_PAGE_SLUG              = 'pawaverify-decline-verification-request';
	const SETTINGS_PAGE_SLUG             = 'pawaverify-settings';
	const OPTION_KEY                     = 'pawaverify_settings';
	const SETTINGS_GROUP                 = 'pawaverify_settings';
	const VERSION                        = '1.3.4';
	const SETTINGS_SCRIPT_HANDLE         = 'pawaverify-settings';
	const SETTINGS_STYLE_HANDLE          = 'pawaverify-settings';

	private $settings_page_hook = '';

	public function __construct() {
		add_filter( 'user_row_actions', array( $this, 'add_row_action' ), 10, 2 );
		add_filter( 'bulk_actions-users', array( $this, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-users', array( $this, 'handle_bulk_action' ), 10, 3 );
		add_action( 'load-users.php', array( $this, 'maybe_handle_bulk_decline' ) );
		add_action( 'admin_notices', array( $this, 'dependency_notice' ), 5 );
		add_action( 'admin_notices', array( $this, 'admin_notice' ) );
		add_filter( 'manage_users_columns', array( $this, 'add_status_columns' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_status_columns' ), 10, 3 );
		add_action( 'restrict_manage_users', array( $this, 'render_users_filters' ), 10, 2 );
		add_action( 'pre_get_users', array( $this, 'filter_users_by_verification_status' ) );
		add_action( 'admin_menu', array( $this, 'register_admin_pages' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'bp_verified_member_verified_status_updated', array( $this, 'handle_verified_member_status_update' ), 20, 2 );
		add_action( 'wp_ajax_pawaverify_preview_email', array( $this, 'preview_decline_email' ) );
		add_action( 'wp_ajax_pawaverify_send_test_email', array( $this, 'send_test_decline_email' ) );
		add_filter( 'option_page_capability_' . self::SETTINGS_GROUP, array( $this, 'settings_capability' ) );
	}

	private function get_request_status( $user_id ) {
		return (string) get_user_meta( $user_id, self::META_KEY, true );
	}

	private function user_has_pending_request( $user_id ) {
		return self::STATUS_PENDING === $this->get_request_status( $user_id );
	}

	public function dependency_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$missing = array();
		if ( ! defined( 'BP_VERSION' ) ) {
			$missing[] = __( 'BuddyPress', 'pawaverify' );
		}

		if ( ! class_exists( 'BP_Verified_Member' ) ) {
			$missing[] = __( 'Verified Member for BuddyPress', 'pawaverify' );
		}

		if ( empty( $missing ) ) {
			return;
		}

		$message = sprintf(
			/* translators: %s: comma-separated list of required plugins. */
			__( 'PawaVerify requires the following plugin(s) to be installed and active: %s.', 'pawaverify' ),
			implode( ', ', $missing )
		);

		echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
	}

	private function current_user_can_decline( $user_id = 0 ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return false;
		}

		return ! $user_id || current_user_can( 'edit_user', $user_id );
	}

	private function get_single_action_url( $user_id, $redirect_to = '' ) {
		$args = array(
			'page'    => self::DECLINE_PAGE_SLUG,
			'user_id' => absint( $user_id ),
		);

		if ( $redirect_to ) {
			$args['redirect_to'] = $redirect_to;
		}

		$url = add_query_arg( $args, admin_url( 'admin.php' ) );

		return wp_nonce_url( $url, self::ACTION_DECLINE . '_' . absint( $user_id ) );
	}

	private function get_decline_redirect_url() {
		$redirect_to = '';

		if ( isset( $_REQUEST['redirect_to'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) );
		} elseif ( isset( $_REQUEST['_wp_http_referer'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_REQUEST['_wp_http_referer'] ) );
		} elseif ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$redirect_to = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}

		$redirect_to = $this->normalize_admin_redirect_url( $redirect_to );

		if ( false !== strpos( $redirect_to, 'page=' . self::DECLINE_PAGE_SLUG ) ) {
			$redirect_to = admin_url( 'users.php' );
		}

		return remove_query_arg(
			array(
				'pawaverify_declined_count',
				'pawaverify_decline_email_sent',
				'pawaverify_decline_email_failed',
				'pawaverify_decline_reason_required',
				'_wpnonce',
				'_wp_http_referer',
				'action',
				'action2',
				'users',
				'pawaverify_bulk_decline_reason',
			),
			$redirect_to
		);
	}

	private function normalize_admin_redirect_url( $redirect_to ) {
		$redirect_to = trim( (string) $redirect_to );

		if ( '' === $redirect_to ) {
			return admin_url( 'users.php' );
		}

		$admin_path = (string) wp_parse_url( admin_url(), PHP_URL_PATH );
		if ( $admin_path && 0 === strpos( $redirect_to, $admin_path ) ) {
			$redirect_to = admin_url( ltrim( substr( $redirect_to, strlen( $admin_path ) ), '/' ) );
		} elseif ( 0 === strpos( $redirect_to, 'users.php' ) ) {
			$redirect_to = admin_url( $redirect_to );
		}

		return wp_validate_redirect( $redirect_to, admin_url( 'users.php' ) );
	}

	public function add_row_action( $actions, $user ) {
		if ( ! $this->current_user_can_decline( $user->ID ) || ! $this->user_has_pending_request( $user->ID ) ) {
			return $actions;
		}

		$actions[ self::ACTION_DECLINE ] = sprintf(
			'<a href="%1$s" style="color:#b32d2e;">%2$s</a>',
			esc_url( $this->get_single_action_url( $user->ID, $this->get_decline_redirect_url() ) ),
			esc_html__( 'Decline verification request', 'pawaverify' )
		);

		return $actions;
	}

	public function register_bulk_action( $bulk_actions ) {
		$bulk_actions[ self::BULK_ACTION_DECLINE ] = __( 'Decline verification requests', 'pawaverify' );
		return $bulk_actions;
	}

	public function handle_bulk_action( $redirect_to, $doaction, $user_ids ) {
		if ( self::BULK_ACTION_DECLINE !== $doaction ) {
			return $redirect_to;
		}

		return $this->process_bulk_decline( $redirect_to, $user_ids );
	}

	public function maybe_handle_bulk_decline() {
		$doaction = $this->get_requested_bulk_action();
		if ( self::BULK_ACTION_DECLINE !== $doaction ) {
			return;
		}

		if ( ! $this->current_user_can_decline() ) {
			wp_die( esc_html__( 'You are not allowed to decline verification requests.', 'pawaverify' ), 403 );
		}

		check_admin_referer( 'bulk-users' );

		$redirect_to = $this->process_bulk_decline( $this->get_decline_redirect_url(), $this->get_selected_bulk_user_ids() );
		wp_safe_redirect( $redirect_to );
		exit;
	}

	private function get_requested_bulk_action() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( $action && '-1' !== $action ) {
			return $action;
		}

		$action = isset( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '';
		return '-1' !== $action ? $action : '';
	}

	private function get_selected_bulk_user_ids() {
		$user_ids = isset( $_REQUEST['users'] ) ? (array) wp_unslash( $_REQUEST['users'] ) : array();
		$user_ids = array_filter( array_map( 'absint', $user_ids ) );

		return array_values( array_unique( $user_ids ) );
	}

	private function process_bulk_decline( $redirect_to, $user_ids ) {
		if ( ! $this->current_user_can_decline() ) {
			return $redirect_to;
		}

		$user_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return add_query_arg( 'pawaverify_declined_count', 0, $redirect_to );
		}

		$reason = isset( $_REQUEST['pawaverify_bulk_decline_reason'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['pawaverify_bulk_decline_reason'] ) ) : '';
		$settings = $this->get_settings();

		if ( ! empty( $settings['require_reason'] ) && '' === $reason ) {
			return add_query_arg( 'pawaverify_decline_reason_required', 1, $redirect_to );
		}

		$declined = 0;
		$email_sent = 0;
		$email_failed = 0;

		foreach ( $user_ids as $user_id ) {
			if ( ! $this->current_user_can_decline( $user_id ) ) {
				continue;
			}

			$result = $this->decline_request( $user_id, $reason );
			if ( empty( $result['declined'] ) ) {
				continue;
			}

			$declined++;
			if ( 'sent' === $result['email_status'] ) {
				$email_sent++;
			} elseif ( 'failed' === $result['email_status'] ) {
				$email_failed++;
			}
		}

		return add_query_arg(
			array(
				'pawaverify_declined_count'       => $declined,
				'pawaverify_decline_email_sent'   => $email_sent,
				'pawaverify_decline_email_failed' => $email_failed,
			),
			$redirect_to
		);
	}

	public function register_admin_pages() {
		$this->settings_page_hook = add_users_page(
			__( 'PawaVerify Settings', 'pawaverify' ),
			__( 'PawaVerify', 'pawaverify' ),
			self::CAPABILITY,
			self::SETTINGS_PAGE_SLUG,
			array( $this, 'render_settings_page' )
		);

		add_submenu_page(
			null,
			__( 'Decline Verification Request', 'pawaverify' ),
			__( 'Decline Verification Request', 'pawaverify' ),
			self::CAPABILITY,
			self::DECLINE_PAGE_SLUG,
			array( $this, 'render_single_decline_page' )
		);
	}

	public function enqueue_admin_assets( $hook_suffix ) {
		if ( $hook_suffix !== $this->settings_page_hook ) {
			return;
		}

		$plugin_url = plugin_dir_url( __FILE__ );

		wp_enqueue_style(
			self::SETTINGS_STYLE_HANDLE,
			$plugin_url . 'assets/css/settings.css',
			array(),
			self::VERSION
		);

		wp_enqueue_script(
			self::SETTINGS_SCRIPT_HANDLE,
			$plugin_url . 'assets/js/settings.js',
			array( 'jquery' ),
			self::VERSION,
			true
		);

		$config = array(
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'pawaverify_email_tools' ),
			'optionName' => self::OPTION_KEY,
			'messages'   => array(
				'updatingPreview'       => __( 'Updating preview...', 'pawaverify' ),
				'previewFailed'          => __( 'Preview could not be generated.', 'pawaverify' ),
				'sendingTestEmail'       => __( 'Sending test email...', 'pawaverify' ),
				'testEmailRequestFinished' => __( 'Test email request finished.', 'pawaverify' ),
				'testEmailFailed'        => __( 'Test email could not be sent.', 'pawaverify' ),
			),
		);

		wp_add_inline_script(
			self::SETTINGS_SCRIPT_HANDLE,
			'window.pawaVerifyEmailTools = ' . wp_json_encode( $config ) . ';',
			'before'
		);
	}

	public function render_single_decline_page() {
		$user_id = isset( $_REQUEST['user_id'] ) ? absint( $_REQUEST['user_id'] ) : 0;
		$user = $user_id ? get_userdata( $user_id ) : false;

		if ( ! $user || ! $this->current_user_can_decline( $user_id ) ) {
			wp_die( esc_html__( 'You are not allowed to decline this verification request.', 'pawaverify' ), 403 );
		}

		check_admin_referer( self::ACTION_DECLINE . '_' . $user_id );

		$redirect_to = $this->get_decline_redirect_url();

		if ( ! $this->user_has_pending_request( $user_id ) ) {
			wp_safe_redirect( add_query_arg( 'pawaverify_declined_count', 0, $redirect_to ) );
			exit;
		}

		$reason = '';
		$error = '';
		if ( 'POST' === strtoupper( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) && isset( $_POST['pawaverify_decline_submit'] ) ) {
			$reason = isset( $_POST['pawaverify_decline_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['pawaverify_decline_reason'] ) ) : '';
			$settings = $this->get_settings();

			if ( ! empty( $settings['require_reason'] ) && '' === $reason ) {
				$error = __( 'Please provide a reason before declining this verification request.', 'pawaverify' );
			} else {
				$result = $this->decline_request( $user_id, $reason );
				$redirect_args = array(
					'pawaverify_declined_count'      => ! empty( $result['declined'] ) ? 1 : 0,
					'pawaverify_decline_email_sent'  => 'sent' === $result['email_status'] ? 1 : 0,
					'pawaverify_decline_email_failed' => 'failed' === $result['email_status'] ? 1 : 0,
				);

				wp_safe_redirect( add_query_arg( $redirect_args, $redirect_to ) );
				exit;
			}
		}

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Decline verification request', 'pawaverify' ); ?></h1>
			<p>
				<?php
				printf(
					/* translators: %s: user display name. */
					esc_html__( 'Decline the pending verification request for %s.', 'pawaverify' ),
					'<strong>' . esc_html( $user->display_name ) . '</strong>'
				);
				?>
			</p>

			<?php if ( $error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $this->get_single_action_url( $user_id, $redirect_to ) ); ?>">
				<?php wp_nonce_field( self::ACTION_DECLINE . '_' . $user_id ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="pawaverify_decline_reason"><?php esc_html_e( 'Reason for decline', 'pawaverify' ); ?></label></th>
						<td>
							<textarea name="pawaverify_decline_reason" id="pawaverify_decline_reason" class="large-text" rows="5"><?php echo esc_textarea( $reason ); ?></textarea>
							<p class="description"><?php esc_html_e( 'This is saved to the user record and can be included in the email notification.', 'pawaverify' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Decline verification request', 'pawaverify' ), 'delete', 'pawaverify_decline_submit', false ); ?>
				<a class="button button-secondary" href="<?php echo esc_url( $redirect_to ); ?>"><?php esc_html_e( 'Cancel', 'pawaverify' ); ?></a>
			</form>
		</div>
		<?php
	}

	private function decline_request( $user_id, $reason = '' ) {
		$result = array(
			'declined'                  => false,
			'email_status'              => 'not_sent',
		);

		if ( ! $this->user_has_pending_request( $user_id ) || ! get_userdata( $user_id ) ) {
			return $result;
		}

		$declined_at = current_time( 'mysql', true );
		$declined_by = get_current_user_id();

		update_user_meta( $user_id, self::META_KEY, self::STATUS_DECLINED );
		update_user_meta( $user_id, self::DECLINED_AT_META_KEY, $declined_at );
		update_user_meta( $user_id, self::DECLINED_BY_META_KEY, $declined_by );

		if ( '' === $reason ) {
			delete_user_meta( $user_id, self::DECLINE_REASON_META_KEY );
		} else {
			update_user_meta( $user_id, self::DECLINE_REASON_META_KEY, $reason );
		}

		$result['declined'] = true;
		$result['email_status'] = $this->send_decline_email( $user_id, $reason );

		$entry = array(
			'reason'             => $reason,
			'declined_at'        => $declined_at,
			'declined_by'        => $declined_by,
			'email_status'       => $result['email_status'],
		);
		$this->append_decline_log( $user_id, $entry );

		return $result;
	}

	/**
	 * Resolve a pending PawaVerify request when Verified Member reports that the user is verified.
	 *
	 * Verified Member fires this action for manual, bulk, role-based, and member-type verification.
	 */
	public function handle_verified_member_status_update( $user_id, $status ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || 'verified' !== $status || ! $this->user_has_pending_request( $user_id ) ) {
			return;
		}

		$this->approve_request( $user_id );
	}

	private function approve_request( $user_id ) {
		if ( ! get_userdata( $user_id ) || ! $this->user_has_pending_request( $user_id ) ) {
			return false;
		}

		$approved_at = current_time( 'mysql', true );
		$approved_by = get_current_user_id();

		update_user_meta( $user_id, self::META_KEY, self::STATUS_APPROVED );
		update_user_meta( $user_id, self::APPROVED_AT_META_KEY, $approved_at );
		update_user_meta( $user_id, self::APPROVED_BY_META_KEY, $approved_by );

		$email_status = $this->send_approval_email( $user_id );
		update_user_meta( $user_id, self::APPROVAL_EMAIL_STATUS_META_KEY, $email_status );

		return true;
	}

	private function append_decline_log( $user_id, $entry ) {
		$log = get_user_meta( $user_id, self::DECLINE_LOG_META_KEY, true );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );
		update_user_meta( $user_id, self::DECLINE_LOG_META_KEY, array_slice( $log, 0, 20 ) );
	}

	private function get_latest_decline_log( $user_id ) {
		$log = get_user_meta( $user_id, self::DECLINE_LOG_META_KEY, true );
		return is_array( $log ) && ! empty( $log[0] ) && is_array( $log[0] ) ? $log[0] : array();
	}

	private function send_decline_email( $user_id, $reason ) {
		$settings = $this->get_settings();
		if ( empty( $settings['send_email'] ) ) {
			return 'disabled';
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return 'failed';
		}

		$email = $this->build_decline_email( $user->display_name, $reason, $settings );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		return wp_mail( $user->user_email, $email['subject'], $email['body'], $headers ) ? 'sent' : 'failed';
	}

	private function send_approval_email( $user_id ) {
		$settings = $this->get_settings();
		if ( empty( $settings['send_approval_email'] ) ) {
			return 'disabled';
		}

		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return 'failed';
		}

		$email = $this->build_approval_email( $user->display_name, $settings );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		return wp_mail( $user->user_email, $email['subject'], $email['body'], $headers ) ? 'sent' : 'failed';
	}

	private function build_decline_email( $display_name, $reason, $settings ) {
		$replacements = array(
			'{display_name}'              => esc_html( $display_name ),
			'{site_name}'                 => esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			'{decline_reason}'            => esc_html( $reason ? $reason : __( 'No reason was provided.', 'pawaverify' ) ),
			'{resubmission_instructions}' => esc_html( $settings['resubmission_instructions'] ),
		);

		return array(
			'subject' => wp_strip_all_tags( strtr( $settings['email_subject'], $replacements ) ),
			'body'    => strtr( wpautop( wp_kses_post( $settings['email_message'] ) ), $replacements ),
		);
	}

	private function build_approval_email( $display_name, $settings ) {
		$replacements = array(
			'{display_name}' => esc_html( $display_name ),
			'{site_name}'    => esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
		);

		return array(
			'subject' => wp_strip_all_tags( strtr( $settings['approval_email_subject'], $replacements ) ),
			'body'    => strtr( wpautop( wp_kses_post( $settings['approval_email_message'] ) ), $replacements ),
		);
	}

	private function get_email_tool_settings() {
		$settings = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : $this->get_settings();
		return wp_parse_args( $this->sanitize_settings( $settings ), $this->get_default_settings() );
	}

	private function get_requested_email_template_type() {
		$type = isset( $_POST['template_type'] ) ? sanitize_key( wp_unslash( $_POST['template_type'] ) ) : 'decline';
		return 'approval' === $type ? 'approval' : 'decline';
	}

	private function get_test_email_content( $settings, $template_type = 'decline' ) {
		$current_user = wp_get_current_user();
		$display_name = ! empty( $current_user->display_name ) ? $current_user->display_name : __( 'PawaVerify Administrator', 'pawaverify' );

		if ( 'approval' === $template_type ) {
			return $this->build_approval_email( $display_name, $settings );
		}

		$reason = __( 'Example: Please upload a clearer copy of your identification document and submit your request again.', 'pawaverify' );

		return $this->build_decline_email( $display_name, $reason, $settings );
	}

	private function authorize_email_tool_request() {
		check_ajax_referer( 'pawaverify_email_tools', 'nonce' );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to test this email.', 'pawaverify' ) ), 403 );
		}
	}

	public function preview_decline_email() {
		$this->authorize_email_tool_request();
		wp_send_json_success( $this->get_test_email_content( $this->get_email_tool_settings(), $this->get_requested_email_template_type() ) );
	}

	public function send_test_decline_email() {
		$this->authorize_email_tool_request();

		$recipient = isset( $_POST['recipient'] ) ? sanitize_email( wp_unslash( $_POST['recipient'] ) ) : '';
		if ( ! is_email( $recipient ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid test email address.', 'pawaverify' ) ), 400 );
		}

		$email = $this->get_test_email_content( $this->get_email_tool_settings(), $this->get_requested_email_template_type() );
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( ! wp_mail( $recipient, $email['subject'], $email['body'], $headers ) ) {
			wp_send_json_error( array( 'message' => __( 'WordPress could not send the test email. Check your mail or SMTP configuration.', 'pawaverify' ) ), 500 );
		}

		wp_send_json_success( array( 'message' => __( 'Test email sent. Check the recipient inbox and spam folder.', 'pawaverify' ) ) );
	}

	public function admin_notice() {
		if ( isset( $_GET['pawaverify_decline_reason_required'] ) ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'A decline reason is required. No verification requests were changed.', 'pawaverify' ) . '</p></div>';
		}

		if ( ! isset( $_GET['pawaverify_declined_count'] ) ) {
			return;
		}

		$count = absint( $_GET['pawaverify_declined_count'] );
		if ( 1 === $count ) {
			$message = __( '1 verification request declined.', 'pawaverify' );
		} elseif ( $count > 1 ) {
			$message = sprintf( __( '%d verification requests declined.', 'pawaverify' ), $count );
		} else {
			$message = __( 'No pending verification requests were declined.', 'pawaverify' );
		}

		$email_sent = isset( $_GET['pawaverify_decline_email_sent'] ) ? absint( $_GET['pawaverify_decline_email_sent'] ) : 0;
		$email_failed = isset( $_GET['pawaverify_decline_email_failed'] ) ? absint( $_GET['pawaverify_decline_email_failed'] ) : 0;
		if ( $email_sent ) {
			$message .= ' ' . sprintf( _n( '%d email notification sent.', '%d email notifications sent.', $email_sent, 'pawaverify' ), $email_sent );
		}

		echo '<div class="notice ' . ( $count ? 'notice-success' : 'notice-warning' ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';

		if ( $email_failed ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( sprintf( _n( '%d email notification could not be sent. Check your mail configuration.', '%d email notifications could not be sent. Check your mail configuration.', $email_failed, 'pawaverify' ), $email_failed ) ) . '</p></div>';
		}
	}

	public function add_status_columns( $columns ) {
		$columns['pawaverify_verification_request_status'] = __( 'Verification Request', 'pawaverify' );
		$columns['pawaverify_verification_decline_details'] = __( 'Decision Details', 'pawaverify' );
		return $columns;
	}

	public function render_status_columns( $output, $column_name, $user_id ) {
		if ( 'pawaverify_verification_request_status' === $column_name ) {
			$status = $this->get_request_status( $user_id );

			if ( self::STATUS_PENDING === $status ) {
				return esc_html__( 'Pending', 'pawaverify' );
			}

			if ( self::STATUS_DECLINED === $status ) {
				return esc_html__( 'Declined', 'pawaverify' );
			}

			if ( self::STATUS_APPROVED === $status ) {
				return esc_html__( 'Approved', 'pawaverify' );
			}

			return '&mdash;';
		}

		$status = $this->get_request_status( $user_id );
		if ( 'pawaverify_verification_decline_details' !== $column_name || ! in_array( $status, array( self::STATUS_DECLINED, self::STATUS_APPROVED ), true ) ) {
			return $output;
		}

		if ( self::STATUS_APPROVED === $status ) {
			return $this->render_approval_details( $user_id );
		}

		$reason = (string) get_user_meta( $user_id, self::DECLINE_REASON_META_KEY, true );
		$declined_at = (string) get_user_meta( $user_id, self::DECLINED_AT_META_KEY, true );
		$declined_by = absint( get_user_meta( $user_id, self::DECLINED_BY_META_KEY, true ) );
		$details = array();

		$details[] = $reason ? esc_html( $reason ) : '<em>' . esc_html__( 'No reason provided', 'pawaverify' ) . '</em>';

		if ( $declined_at ) {
			$details[] = sprintf(
				/* translators: %s: formatted date. */
				esc_html__( 'Declined: %s', 'pawaverify' ),
				esc_html( get_date_from_gmt( $declined_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
			);
		}

		if ( $declined_by ) {
			$admin = get_userdata( $declined_by );
			if ( $admin ) {
				$details[] = sprintf(
					/* translators: %s: administrator display name. */
					esc_html__( 'By: %s', 'pawaverify' ),
					esc_html( $admin->display_name )
				);
			}
		}

		$latest_log = $this->get_latest_decline_log( $user_id );
		if ( isset( $latest_log['email_status'] ) && 'sent' === $latest_log['email_status'] ) {
			$details[] = esc_html__( 'Email sent', 'pawaverify' );
		}

		return implode( '<br />', $details );
	}

	private function render_approval_details( $user_id ) {
		$approved_at = (string) get_user_meta( $user_id, self::APPROVED_AT_META_KEY, true );
		$approved_by = absint( get_user_meta( $user_id, self::APPROVED_BY_META_KEY, true ) );
		$email_status = (string) get_user_meta( $user_id, self::APPROVAL_EMAIL_STATUS_META_KEY, true );
		$details = array();

		if ( $approved_at ) {
			$details[] = sprintf(
				/* translators: %s: formatted date. */
				esc_html__( 'Approved: %s', 'pawaverify' ),
				esc_html( get_date_from_gmt( $approved_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
			);
		}

		if ( $approved_by ) {
			$admin = get_userdata( $approved_by );
			if ( $admin ) {
				$details[] = sprintf(
					/* translators: %s: administrator display name. */
					esc_html__( 'By: %s', 'pawaverify' ),
					esc_html( $admin->display_name )
				);
			}
		}

		if ( 'sent' === $email_status ) {
			$details[] = esc_html__( 'Approval email sent', 'pawaverify' );
		}

		return $details ? implode( '<br />', $details ) : '&mdash;';
	}

	public function render_users_filters( $which = 'top' ) {
		if ( 'top' !== $which ) {
			return;
		}

		$selected_status = isset( $_REQUEST['pawaverify_verification_status'] ) ? sanitize_key( wp_unslash( $_REQUEST['pawaverify_verification_status'] ) ) : '';
		?>
		<label class="screen-reader-text" for="pawaverify_verification_status"><?php esc_html_e( 'Filter by verification request status', 'pawaverify' ); ?></label>
		<select name="pawaverify_verification_status" id="pawaverify_verification_status">
			<option value=""><?php esc_html_e( 'All verification requests', 'pawaverify' ); ?></option>
			<option value="<?php echo esc_attr( self::STATUS_PENDING ); ?>" <?php selected( self::STATUS_PENDING, $selected_status ); ?>><?php esc_html_e( 'Pending verification requests', 'pawaverify' ); ?></option>
			<option value="<?php echo esc_attr( self::STATUS_APPROVED ); ?>" <?php selected( self::STATUS_APPROVED, $selected_status ); ?>><?php esc_html_e( 'Approved verification requests', 'pawaverify' ); ?></option>
			<option value="<?php echo esc_attr( self::STATUS_DECLINED ); ?>" <?php selected( self::STATUS_DECLINED, $selected_status ); ?>><?php esc_html_e( 'Declined verification requests', 'pawaverify' ); ?></option>
		</select>
		<label class="screen-reader-text" for="pawaverify_bulk_decline_reason"><?php esc_html_e( 'Reason for bulk decline', 'pawaverify' ); ?></label>
		<input type="text" name="pawaverify_bulk_decline_reason" id="pawaverify_bulk_decline_reason" value="" placeholder="<?php esc_attr_e( 'Reason for bulk decline', 'pawaverify' ); ?>" />
		<?php
	}

	public function filter_users_by_verification_status( $query ) {
		global $pagenow;

		if ( ! is_admin() || 'users.php' !== $pagenow || empty( $_REQUEST['pawaverify_verification_status'] ) ) {
			return;
		}

		$status = sanitize_key( wp_unslash( $_REQUEST['pawaverify_verification_status'] ) );
		if ( ! in_array( $status, array( self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_DECLINED ), true ) ) {
			return;
		}

		$meta_query = $query->get( 'meta_query' );
		$meta_query = is_array( $meta_query ) ? $meta_query : array();
		$meta_query[] = array(
			'key'   => self::META_KEY,
			'value' => $status,
		);
		$query->set( 'meta_query', $meta_query );
	}

	public function register_settings() {
		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_KEY,
			array( $this, 'sanitize_settings' )
		);
	}

	public function settings_capability() {
		return self::CAPABILITY;
	}

	private function get_default_settings() {
		return array(
			'send_email'                => 1,
			'send_approval_email'       => 1,
			'require_reason'             => 0,
			'email_subject'              => __( 'Your verification request was declined', 'pawaverify' ),
			'email_message'              => '<p>' . __( 'Hello {display_name},', 'pawaverify' ) . '</p><p>' . __( 'Your verification request at {site_name} was declined.', 'pawaverify' ) . '</p><p><strong>' . __( 'Reason:', 'pawaverify' ) . '</strong> {decline_reason}</p><p>{resubmission_instructions}</p>',
			'resubmission_instructions' => __( 'Please review your profile details and submit a new verification request when you are ready.', 'pawaverify' ),
			'approval_email_subject'     => __( 'Your verification request was approved', 'pawaverify' ),
			'approval_email_message'     => '<p>' . __( 'Hello {display_name},', 'pawaverify' ) . '</p><p>' . __( 'Great news - your verification request at {site_name} has been approved.', 'pawaverify' ) . '</p><p>' . __( 'Your verified member badge is now active.', 'pawaverify' ) . '</p>',
		);
	}

	private function get_settings() {
		$settings = get_option( self::OPTION_KEY, array() );
		return wp_parse_args( is_array( $settings ) ? $settings : array(), $this->get_default_settings() );
	}

	public function sanitize_settings( $settings ) {
		$settings = is_array( $settings ) ? $settings : array();

		return array(
			'send_email'                => empty( $settings['send_email'] ) ? 0 : 1,
			'send_approval_email'       => empty( $settings['send_approval_email'] ) ? 0 : 1,
			'require_reason'             => empty( $settings['require_reason'] ) ? 0 : 1,
			'email_subject'              => isset( $settings['email_subject'] ) ? sanitize_text_field( $settings['email_subject'] ) : '',
			'email_message'              => isset( $settings['email_message'] ) ? wp_kses_post( $settings['email_message'] ) : '',
			'resubmission_instructions' => isset( $settings['resubmission_instructions'] ) ? sanitize_textarea_field( $settings['resubmission_instructions'] ) : '',
			'approval_email_subject'     => isset( $settings['approval_email_subject'] ) ? sanitize_text_field( $settings['approval_email_subject'] ) : '',
			'approval_email_message'     => isset( $settings['approval_email_message'] ) ? wp_kses_post( $settings['approval_email_message'] ) : '',
		);
	}

	public function render_settings_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = $this->get_settings();
		$field_name = self::OPTION_KEY;
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'PawaVerify Settings', 'pawaverify' ); ?></h1>
			<form id="pawaverify-settings-form" method="post" action="options.php">
				<?php settings_fields( self::SETTINGS_GROUP ); ?>
				<h2><?php esc_html_e( 'Declined-request email', 'pawaverify' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Decline email notification', 'pawaverify' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $field_name ); ?>[send_email]" value="1" <?php checked( ! empty( $settings['send_email'] ) ); ?> /> <?php esc_html_e( 'Email users when their request is declined', 'pawaverify' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Require a reason', 'pawaverify' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $field_name ); ?>[require_reason]" value="1" <?php checked( ! empty( $settings['require_reason'] ) ); ?> /> <?php esc_html_e( 'Require a reason for both single and bulk declines', 'pawaverify' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="pawaverify_email_subject"><?php esc_html_e( 'Email subject', 'pawaverify' ); ?></label></th>
						<td><input type="text" class="regular-text" name="<?php echo esc_attr( $field_name ); ?>[email_subject]" id="pawaverify_email_subject" value="<?php echo esc_attr( $settings['email_subject'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="pawaverify_email_message"><?php esc_html_e( 'Email message', 'pawaverify' ); ?></label></th>
						<td>
							<textarea class="large-text code" rows="10" name="<?php echo esc_attr( $field_name ); ?>[email_message]" id="pawaverify_email_message"><?php echo esc_textarea( $settings['email_message'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Allowed placeholders: {display_name}, {site_name}, {decline_reason}, {resubmission_instructions}. Basic HTML is allowed.', 'pawaverify' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pawaverify_resubmission_instructions"><?php esc_html_e( 'Resubmission instructions', 'pawaverify' ); ?></label></th>
						<td><textarea class="large-text" rows="3" name="<?php echo esc_attr( $field_name ); ?>[resubmission_instructions]" id="pawaverify_resubmission_instructions"><?php echo esc_textarea( $settings['resubmission_instructions'] ); ?></textarea></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Verified-user email', 'pawaverify' ); ?></h2>
				<p><?php esc_html_e( 'This email is sent when Verified Member confirms a pending verification request has been approved.', 'pawaverify' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Approval email notification', 'pawaverify' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $field_name ); ?>[send_approval_email]" value="1" <?php checked( ! empty( $settings['send_approval_email'] ) ); ?> /> <?php esc_html_e( 'Email users when their verification request is approved', 'pawaverify' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><label for="pawaverify_approval_email_subject"><?php esc_html_e( 'Email subject', 'pawaverify' ); ?></label></th>
						<td><input type="text" class="regular-text" name="<?php echo esc_attr( $field_name ); ?>[approval_email_subject]" id="pawaverify_approval_email_subject" value="<?php echo esc_attr( $settings['approval_email_subject'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="pawaverify_approval_email_message"><?php esc_html_e( 'Email message', 'pawaverify' ); ?></label></th>
						<td>
							<textarea class="large-text code" rows="8" name="<?php echo esc_attr( $field_name ); ?>[approval_email_message]" id="pawaverify_approval_email_message"><?php echo esc_textarea( $settings['approval_email_message'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Allowed placeholders: {display_name}, {site_name}. Basic HTML is allowed.', 'pawaverify' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Test email delivery', 'pawaverify' ); ?></h2>
				<p><?php esc_html_e( 'Send the current, unsaved email template to any address you choose. This does not save your settings.', 'pawaverify' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="pawaverify_test_email_type"><?php esc_html_e( 'Email template', 'pawaverify' ); ?></label></th>
						<td>
							<select id="pawaverify_test_email_type">
								<option value="decline"><?php esc_html_e( 'Declined-request email', 'pawaverify' ); ?></option>
								<option value="approval"><?php esc_html_e( 'Verified-user email', 'pawaverify' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pawaverify_test_email_recipient"><?php esc_html_e( 'Test recipient', 'pawaverify' ); ?></label></th>
						<td>
							<input type="email" class="regular-text" id="pawaverify_test_email_recipient" placeholder="name@example.com" />
							<button type="button" class="button button-secondary" id="pawaverify_send_test_email"><?php esc_html_e( 'Send test email', 'pawaverify' ); ?></button>
							<span id="pawaverify_test_email_result" aria-live="polite"></span>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Live email preview', 'pawaverify' ); ?></h2>
				<p><?php esc_html_e( 'Choose a template above. This preview uses an example recipient and, for decline emails, an example reason. It updates as you edit the relevant template.', 'pawaverify' ); ?></p>
				<div class="card pawaverify-email-preview">
					<p><strong><?php esc_html_e( 'Subject:', 'pawaverify' ); ?></strong> <span id="pawaverify_email_preview_subject"></span></p>
					<p id="pawaverify_email_preview_status" aria-live="polite"></p>
					<div id="pawaverify_email_preview_body" class="pawaverify-email-preview__body" aria-label="<?php esc_attr_e( 'PawaVerify email preview', 'pawaverify' ); ?>"></div>
				</div>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}

new PawaVerify_Verification_Requests();
