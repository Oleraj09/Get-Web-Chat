<?php
/**
 * Plugin Name: Chatrix Web Chat
 * Plugin URI: https://github.com/Oleraj09/get-Web-Chat
 * Description: Chatrix Web Chat is a premium standalone live chat plugin for WordPress that allows you to run a high-end chat interface directly on your site.
 * Version: 1.0.0
 * Author: Oleraj Hossin
 * Author URI: https://olerajhossin.top
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: chatrix-web-chat
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class Chatrix_Web_Chat {

	public function __construct() {
		register_activation_hook( __FILE__, array( $this, 'create_db_table' ) );
		register_activation_hook( __FILE__, array( $this, 'schedule_media_cleanup' ) );
		register_deactivation_hook( __FILE__, array( $this, 'deactivate_cleanup' ) );
		add_action( 'admin_init', array( $this, 'create_db_table' ) );
		add_action( 'admin_init', array( $this, 'schedule_media_cleanup' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_footer', array( $this, 'render_chat_widget' ) );
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'chatrix_cleanup_expired_media', array( $this, 'cleanup_expired_media' ) );
	}

	public function create_db_table() {
		global $wpdb;
		$table_name = $wpdb->prefix . 'chatrix_messages';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			session_id varchar(100) NOT NULL,
			user_name varchar(255) DEFAULT NULL,
			user_phone varchar(100) DEFAULT NULL,
			user_avatar varchar(255) DEFAULT NULL,
			message_text text NOT NULL,
			message_type varchar(50) NOT NULL,
			is_read tinyint(1) DEFAULT 0 NOT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
			PRIMARY KEY  (id)
		) $charset_collate;";

		require_once( ABSPATH . 'wp-admin/includes/upgrade.php' );
		dbDelta( $sql );
	}

	public function register_rest_routes() {
		register_rest_route( 'chatrix/v1', '/save-message', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'save_message_callback' ),
			'permission_callback' => array( $this, 'verify_chat_nonce' ),
		) );

		register_rest_route( 'chatrix/v1', '/dashboard-reply', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'dashboard_reply_callback' ),
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		) );

		register_rest_route( 'chatrix/v1', '/mark-read', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'mark_read_callback' ),
			'permission_callback' => function() {
				return current_user_can( 'manage_options' );
			},
		) );

		register_rest_route( 'chatrix/v1', '/fetch-messages', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'fetch_messages_callback' ),
			'permission_callback' => array( $this, 'verify_chat_nonce' ),
		) );

		register_rest_route( 'chatrix/v1', '/upload-media', array(
			'methods'             => 'POST',
			'callback'            => array( $this, 'upload_media_callback' ),
			'permission_callback' => array( $this, 'verify_chat_nonce' ),
		) );
	}

	public function verify_chat_nonce( $request ) {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', 'Unauthorized access.', array( 'status' => 403 ) );
	}

	public function fetch_messages_callback( $request ) {
		global $wpdb;
		$params = $request->get_json_params();
		$session_id = sanitize_text_field( $params['sessionId'] ?? '' );
		$last_id    = intval( $params['last_id'] ?? 0 );

		if ( empty( $session_id ) ) {
			return new WP_Error( 'missing_data', 'Missing sessionId', array( 'status' => 400 ) );
		}

		$cache_key = 'chatrix_messages_' . md5( $session_id . $last_id );
		$messages  = wp_cache_get( $cache_key, 'chatrix-web-chat' );

		if ( false === $messages ) {
			if ( $session_id === 'all' ) {
				if ( ! current_user_can( 'manage_options' ) ) {
					return new WP_Error( 'rest_forbidden', 'Sorry, you are not allowed to do that.', array( 'status' => 401 ) );
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$messages = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}chatrix_messages WHERE id > %d ORDER BY id ASC", $last_id ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$messages = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}chatrix_messages WHERE session_id = %s AND id > %d ORDER BY id ASC", $session_id, $last_id ) );
			}
			wp_cache_set( $cache_key, $messages, 'chatrix-web-chat', 10 ); // Cache for 10 seconds
		}

		return rest_ensure_response( array( 'success' => true, 'messages' => $messages ) );
	}

	public function mark_read_callback( $request ) {
		global $wpdb;
		$params = $request->get_json_params();
		$session_id = sanitize_text_field( $params['sessionId'] ?? '' );

		if ( ! empty( $session_id ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'chatrix_messages',
				array( 'is_read' => 1 ),
				array( 'session_id' => $session_id ),
				array( '%d' ),
				array( '%s' )
			);
			wp_cache_delete( 'chatrix_unread_count', 'chatrix-web-chat' );
			wp_cache_delete( 'chatrix_dashboard_messages', 'chatrix-web-chat' );
		}

		return rest_ensure_response( array( 'success' => true ) );
	}

	public function save_message_callback( $request ) {
		global $wpdb;
		$params = $request->get_json_params();

		$session_id  = sanitize_text_field( $params['sessionId'] ?? '' );
		$user_name   = sanitize_text_field( $params['userName'] ?? '' );
		$user_phone  = sanitize_text_field( $params['userPhone'] ?? '' );
		$user_avatar = esc_url_raw( $params['userAvatar'] ?? '' );
		$text        = sanitize_text_field( $params['text'] ?? '' );
		$type        = sanitize_text_field( $params['type'] ?? 'user' );

		if ( empty( $session_id ) || empty( $text ) ) {
			return new WP_Error( 'missing_data', 'Missing sessionId or text', array( 'status' => 400 ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'chatrix_messages',
			array(
				'session_id'   => $session_id,
				'user_name'    => $user_name,
				'user_phone'   => $user_phone,
				'user_avatar'  => $user_avatar,
				'message_text' => $text,
				'message_type' => $type,
				'is_read'      => $type === 'bot' ? 1 : 0,
				'created_at'   => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'db_error', 'Failed to insert: ' . $wpdb->last_error, array( 'status' => 500 ) );
		}

		wp_cache_delete( 'chatrix_unread_count', 'chatrix-web-chat' );
		wp_cache_delete( 'chatrix_dashboard_messages', 'chatrix-web-chat' );

		$insert_id = $wpdb->insert_id;

		return rest_ensure_response( array( 'success' => true, 'message_id' => $insert_id ) );
	}

	public function dashboard_reply_callback( $request ) {
		global $wpdb;
		$params = $request->get_json_params();
		$session_id = sanitize_text_field( $params['sessionId'] );
		$text = sanitize_textarea_field( $params['text'] );

		// 1. Save to DB with prepared insert
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'chatrix_messages',
			array(
				'session_id'   => $session_id,
				'user_name'    => 'Admin',
				'message_text' => $text,
				'message_type' => 'bot',
				'is_read'      => 1,
				'created_at'   => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $inserted ) {
			return new WP_Error( 'db_error', 'Failed to insert Admin reply: ' . $wpdb->last_error, array( 'status' => 500 ) );
		}

		wp_cache_delete( 'chatrix_unread_count', 'chatrix-web-chat' );
		wp_cache_delete( 'chatrix_dashboard_messages', 'chatrix-web-chat' );

		$insert_id = $wpdb->insert_id;

		return rest_ensure_response( array( 'success' => true, 'message_id' => $insert_id ) );
	}

	public function upload_media_callback( $request ) {
		require_once( ABSPATH . 'wp-admin/includes/image.php' );
		require_once( ABSPATH . 'wp-admin/includes/file.php' );
		require_once( ABSPATH . 'wp-admin/includes/media.php' );

		$files = $request->get_file_params();

		if ( empty( $files['file'] ) ) {
			return new WP_Error( 'no_file', 'No file was uploaded.', array( 'status' => 400 ) );
		}

		// Rate limit: max 10 uploads per minute per session
		$session_id = sanitize_text_field( $request->get_param( 'sessionId' ) ?? '' );
		$rate_key   = 'chatrix_upload_rate_' . md5( $session_id );
		$upload_times = get_transient( $rate_key );
		if ( ! is_array( $upload_times ) ) {
			$upload_times = array();
		}
		$upload_times[] = time();
		$recent_uploads = array_filter( $upload_times, function( $t ) {
			return $t > ( time() - 60 );
		} );
		if ( count( $recent_uploads ) > 10 ) {
			return new WP_Error( 'rate_limited', 'Too many uploads. Please wait a moment.', array( 'status' => 429 ) );
		}
		set_transient( $rate_key, array_values( $recent_uploads ), 120 );

		$file = $files['file'];
		$allowed_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'm4a', 'mp3', 'wav', 'webm', 'ogg', 'm4b', 'aac', 'pdf' );
		$allowed_mimes = array(
			'image/jpeg', 'image/png', 'image/gif', 'image/webp',
			'audio/mp4', 'audio/mpeg', 'audio/wav', 'audio/webm', 'audio/ogg',
			'audio/aac', 'audio/mp3',
			'video/webm', // browser may tag recorded audio as video/webm
			'application/pdf',
		);

		$file_ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $file_ext, $allowed_exts, true ) ) {
			return new WP_Error( 'invalid_type', 'File type not allowed. Only images, audio, and PDF are permitted.', array( 'status' => 400 ) );
		}

		if ( $file['size'] > 10 * 1024 * 1024 ) {
			return new WP_Error( 'file_too_large', 'File must be under 10MB.', array( 'status' => 400 ) );
		}

		// Verify actual MIME type (not just extension)
		$finfo = finfo_open( FILEINFO_MIME_TYPE );
		$real_mime = finfo_file( $finfo, $file['tmp_name'] );
		finfo_close( $finfo );
		if ( ! in_array( $real_mime, $allowed_mimes, true ) ) {
			return new WP_Error( 'invalid_mime', 'File content type is not allowed.', array( 'status' => 400 ) );
		}

		$attachment_id = media_handle_sideload( $file, 0 );

		if ( is_wp_error( $attachment_id ) ) {
			return new WP_Error( 'upload_failed', $attachment_id->get_error_message(), array( 'status' => 500 ) );
		}

		// Tag attachment with plugin source for cleanup
		wp_update_post( array(
			'ID'           => $attachment_id,
			'comment_status' => 'open',
			'meta_input'   => array(
				'chatrix_source' => 'chat_upload',
			),
		) );

		$url = wp_get_attachment_url( $attachment_id );

		return rest_ensure_response( array(
			'success' => true,
			'url'     => $url,
			'type'    => wp_check_filetype( $url )['ext']
		) );
	}

	public function enqueue_assets() {
		wp_enqueue_style( 'chatrix-google-fonts', plugin_dir_url( __FILE__ ) . 'assets/css/inter.css', array(), '1.0.0' );
		wp_enqueue_style( 'chatrix-frontend-css', plugin_dir_url( __FILE__ ) . 'assets/css/style.css', array( 'chatrix-google-fonts' ), time() );
		wp_enqueue_script( 'chatrix-frontend-js', plugin_dir_url( __FILE__ ) . 'assets/js/chat.js', array( 'jquery' ), time(), true );

		$custom_logo = get_option( 'chatrix_custom_logo', '' );
		$primary_color = get_option( 'chatrix_primary_color', '#25D366' );

		$current_user = wp_get_current_user();
		$is_logged_in = is_user_logged_in();
		$user_phone = '';
		$display_name = '';
		$user_avatar = '';

		if ( $is_logged_in ) {
			$user_phone = get_user_meta( $current_user->ID, 'billing_phone', true ) ?: get_user_meta( $current_user->ID, 'phone', true );
			$display_name = trim( $current_user->user_firstname . ' ' . $current_user->user_lastname );
			if ( empty( $display_name ) ) {
				$display_name = $current_user->display_name ?: $current_user->user_login;
			}
			$user_avatar = get_avatar_url( $current_user->ID );
		}

		wp_localize_script( 'chatrix-frontend-js', 'chatrix_vars', array(
			'custom_logo'  => $custom_logo,
			'home_url'     => get_home_url(),
			'rest_url'     => esc_url_raw( rest_url( 'chatrix/v1/' ) ),
			'nonce'        => wp_create_nonce( 'wp_rest' ),
			'audio_url'    => plugin_dir_url( __FILE__ ) . 'assets/media/notification.mp3',
			'is_logged_in' => $is_logged_in,
			'user_name'    => $display_name,
			'user_phone'   => $user_phone,
			'user_avatar'  => $user_avatar
		) );

		if ( ! empty( $primary_color ) ) {
			$dynamic_css = "
				:root {
					--chatrix-primary: {$primary_color} !important;
					--chatrix-primary-dark: {$primary_color} !important;
					--chatrix-primary-light: {$primary_color} !important;
				}
				#chatrix-floating-btn {
					background: {$primary_color} !important;
					box-shadow: 0 4px 20px {$primary_color}66 !important;
				}
				.chatrix-chat-header {
					background: {$primary_color} !important;
				}
				#chatrix-send {
					background: {$primary_color} !important;
				}
			";
			wp_add_inline_style( 'chatrix-frontend-css', $dynamic_css );
		}
	}

	public function render_chat_widget() {
		$logo_url = plugin_dir_url( __FILE__ ) . 'assets/whatsapp-logo.png';
		$custom_logo = get_option( 'chatrix_custom_logo', '' );

		if ( ! empty( $custom_logo ) ) {
			$logo_url = $custom_logo;
		}
		?>
		<div id="chatrix-chat-container">
			<div id="chatrix-floating-btn" class="pulse" role="button" aria-label="Open Chat" tabindex="0">
				<img id="chatrix-chat-icon" src="<?php echo esc_url( $logo_url ); ?>" alt="Chat Icon">
				<svg id="chatrix-close-icon" style="display:none;" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
			</div>

			<div id="chatrix-chat-window" class="hidden">
				<div id="chatrix-screen-home" class="chatrix-screen active" style="background: linear-gradient(135deg, var(--chatrix-primary) 0%, var(--chatrix-primary-dark) 100%);">
					<div class="chatrix-home-logo-wrap">
						<img src="<?php echo esc_url( $logo_url ); ?>" alt="Company Logo">
					</div>
					<div class="chatrix-home-card">
						<h2>Hi there! 👋<br>How can we help you today?</h2>
						<p>Our support heroes are here to assist you.</p>
						<div class="chatrix-avatar-row">
							<img src="<?php echo esc_url( plugin_dir_url( __FILE__ ) . 'assets/images/avatar-1.svg' ); ?>" alt="Support Agent 1">
							<img src="<?php echo esc_url( plugin_dir_url( __FILE__ ) . 'assets/images/avatar-2.svg' ); ?>" alt="Support Agent 2">
							<img src="<?php echo esc_url( plugin_dir_url( __FILE__ ) . 'assets/images/avatar-3.svg' ); ?>" alt="Support Agent 3">
							<img src="<?php echo esc_url( plugin_dir_url( __FILE__ ) . 'assets/images/avatar-4.svg' ); ?>" alt="Support Agent 4">
							<img src="<?php echo esc_url( plugin_dir_url( __FILE__ ) . 'assets/images/avatar-5.svg' ); ?>" alt="Support Agent 5">
						</div>
					</div>
					<div class="chatrix-home-actions">
						<div id="chatrix-btn-new-chat" class="chatrix-action-card">
							<div class="chatrix-action-icon">💬</div>
							<div class="chatrix-action-text">
								<strong>Start Conversation</strong>
								<span>We usually reply quickly</span>
							</div>
						</div>
						<div id="chatrix-btn-recent-chat" class="chatrix-action-card hidden" style="flex-direction:column; align-items:flex-start; gap:0;" role="button" aria-label="Resume recent conversation">
							<span style="font-size: 13px; color: #666; font-weight: 600;">Recent conversation</span>
							<div style="display:flex; align-items:center; gap:10px; margin-top:8px;">
								<img src="<?php echo esc_url( $logo_url ); ?>" alt="Chat Avatar" style="width:36px; height:36px; border-radius:50%; background:#f0f0f1; padding:4px;">
								<div class="chatrix-action-text">
									<strong><?php echo esc_html( get_option( 'chatrix_chat_title', '155 West' ) ); ?></strong>
									<span class="chatrix-recent-time">Click to resume chat</span>
								</div>
							</div>
						</div>
					</div>
				</div>

				<!-- Screen 2: Form -->
				<div id="chatrix-screen-form" class="chatrix-screen chatrix-screen-alt-bg hidden">
					<div class="chatrix-chat-header-alt">
						<button class="chatrix-back-btn" aria-label="Go back">&larr;</button>
						<img src="<?php echo esc_url( $logo_url ); ?>" class="chatrix-alt-logo" alt="Chat Header Logo">
						<div class="chatrix-alt-titles">
							<h3><?php echo esc_html( get_option( 'chatrix_chat_title', '155 West' ) ); ?></h3>
							<span><?php echo esc_html( get_option( 'chatrix_chat_subheading', 'Typically replies in 1 minute' ) ); ?></span>
						</div>
					</div>
					<div class="chatrix-form-body">
						<div class="chatrix-form-card">
							<p class="chatrix-form-desc">Please share the following information to speak with a customer care representative.</p>
							<div class="chatrix-input-group">
								<label>Full Name <span style="color:red">*</span></label>
								<input type="text" id="chatrix-user-name" placeholder="Enter your name" required>
							</div>
							<div class="chatrix-input-group">
								<label>Phone Number <span style="color:red">*</span></label>
								<input type="text" id="chatrix-user-phone" placeholder="Your phone number here" required>
							</div>
							<button id="chatrix-start-chat" class="chatrix-btn-outline">Start Chat</button>
						</div>
					</div>
				</div>

				<!-- Screen 3: Chat Box -->
				<div id="chatrix-screen-chat" class="chatrix-screen chatrix-screen-alt-bg hidden">
					<div class="chatrix-chat-header-alt">
						<button class="chatrix-back-btn">&larr;</button>
						<img src="<?php echo esc_url( $logo_url ); ?>" class="chatrix-alt-logo">
						<div class="chatrix-alt-titles">
							<h3><?php echo esc_html( get_option( 'chatrix_chat_title', '155 West' ) ); ?></h3>
							<span><?php echo esc_html( get_option( 'chatrix_chat_subheading', 'Typically replies in 1 minute' ) ); ?></span>
						</div>
					</div>
					<div id="chatrix-messages" class="chatrix-chat-body">
						<div id="chatrix-chat-content">
							<div class="chatrix-message chatrix-bot">
								Hi there! 👋 How can we help you today?
							</div>
						</div>
					</div>
					<div class="chatrix-chat-footer">
						<div class="chatrix-input-wrapper">
							<label for="chatrix-file-upload" class="chatrix-attach-btn">📎</label>
							<input type="file" id="chatrix-file-upload" accept="image/*, application/pdf" style="display:none;">
							<input type="text" id="chatrix-input" placeholder="Write your message..." autocomplete="off">
							<button id="chatrix-mic-btn" class="chatrix-mic-btn">🎙️</button>
							<button id="chatrix-send" class="hidden">
								<svg viewBox="0 0 24 24"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"></path></svg>
							</button>
						</div>
					</div>
				</div>
			</div>
		</div>

		<!-- Image Lightbox -->
		<div id="chatrix-image-overlay">
			<img src="" alt="Preview">
		</div>
		<?php
	}

	public function schedule_media_cleanup() {
		if ( ! wp_next_scheduled( 'chatrix_cleanup_expired_media' ) ) {
			wp_schedule_event( time(), 'daily', 'chatrix_cleanup_expired_media' );
		}
	}

	public function deactivate_cleanup() {
		$timestamp = wp_next_scheduled( 'chatrix_cleanup_expired_media' );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, 'chatrix_cleanup_expired_media' );
		}
	}

	public function cleanup_expired_media() {
		// Only delete attachments that were uploaded through this plugin's chat
		$attachments = get_posts( array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => array(
				array(
					'key'     => 'chatrix_source',
					'value'   => 'chat_upload',
				),
			),
			'date_query'     => array(
				array(
					'before' => gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) ),
				),
			),
			'no_found_rows'           => true,
			'update_post_meta_cache'  => false,
			'update_post_term_cache'  => false,
		) );

		foreach ( $attachments as $attachment ) {
			wp_delete_attachment( $attachment->ID, true );
		}
	}

	public function add_settings_page() {
		global $wpdb;

		$unread_count = wp_cache_get( 'chatrix_unread_count', 'chatrix-web-chat' );
		if ( false === $unread_count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$unread_count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}chatrix_messages WHERE is_read = 0 AND message_type = %s", 'user' ) );
			wp_cache_set( 'chatrix_unread_count', $unread_count, 'chatrix-web-chat', 300 );
		}

		$badge = $unread_count > 0 ? " <span class='update-plugins count-{$unread_count}'><span class='plugin-count'>{$unread_count}</span></span>" : '';

		add_menu_page(
			'Chatrix Web Chat',
			'Chatrix Web Chat',
			'manage_options',
			'chatrix-chat-dashboard',
			array( $this, 'chat_dashboard_page_html' ),
			'dashicons-whatsapp',
			30
		);

		add_submenu_page(
			'chatrix-chat-dashboard',
			'Inbox',
			'Inbox' . $badge,
			'manage_options',
			'chatrix-chat-dashboard',
			array( $this, 'chat_dashboard_page_html' )
		);

		add_submenu_page(
			'chatrix-chat-dashboard',
			'Settings',
			'Settings',
			'manage_options',
			'chatrix-settings',
			array( $this, 'settings_page_html' )
		);
	}

	public function register_settings() {
		register_setting( 'chatrix_settings_group', 'chatrix_custom_logo', array( 
			'type'              => 'string',
			'sanitize_callback' => 'esc_url_raw',
			'show_in_rest'      => true,
		) );
		register_setting( 'chatrix_settings_group', 'chatrix_primary_color', array( 
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_hex_color',
			'show_in_rest'      => true,
		) );
		register_setting( 'chatrix_settings_group', 'chatrix_chat_title', array( 
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'show_in_rest'      => true,
		) );
		register_setting( 'chatrix_settings_group', 'chatrix_chat_subheading', array( 
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
			'show_in_rest'      => true,
		) );
	}

	public function enqueue_admin_assets( $hook ) {
		if ( strpos($hook, 'chatrix-chat-dashboard') === false && strpos($hook, 'chatrix-settings') === false ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_style( 'wp-color-picker' );
		
		if ( strpos($hook, 'chatrix-settings') !== false ) {
			wp_enqueue_style( 'chatrix-admin-settings-css', plugin_dir_url( __FILE__ ) . 'assets/css/admin-settings.css', array(), time() );
		}

		if ( strpos($hook, 'chatrix-chat-dashboard') !== false ) {
			wp_enqueue_style( 'chatrix-admin-inbox-css', plugin_dir_url( __FILE__ ) . 'assets/css/admin-inbox.css', array(), time() );
			
			$primary_color = get_option( 'chatrix_primary_color', '#25D366' );
			$dynamic_css = "
				:root { 
					--chatrix-accent: {$primary_color}; 
					--chatrix-accent-soft: {$primary_color}1a;
					--chatrix-primary-dark: #075E54;
				}
				#chatrix-chat-history-container { 
					background-image: url('" . esc_url(plugin_dir_url(__FILE__) . "assets/media/chat-bg.png") . "'); 
				}
			";
			wp_add_inline_style( 'chatrix-admin-inbox-css', $dynamic_css );
		}

		wp_enqueue_script( 'chatrix-admin-js', plugin_dir_url( __FILE__ ) . 'assets/js/admin.js', array( 'jquery', 'wp-color-picker' ), time(), true );
		
		wp_localize_script( 'chatrix-admin-js', 'chatrixAdminVars', array( 
			'nonce' => wp_create_nonce( 'wp_rest' ),
			'fetch_url' => esc_url_raw( rest_url( 'chatrix/v1/fetch-messages' ) ),
			'rest_url'  => esc_url_raw( rest_url( 'chatrix/v1/dashboard-reply' ) ),
			'audio_url' => plugin_dir_url( __FILE__ ) . 'assets/media/notification.mp3'
		) );
	}

	public function settings_page_html() {
		?>
		<div class="wrap chatrix-admin-wrap">
			<div class="chatrix-admin-header">
				<h1>Chatrix Web Chat Settings</h1>
				<p class="description">Configure your chat connection and appearance for a premium experience.</p>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( 'chatrix_settings_group' ); ?>
				
				<div class="chatrix-settings-card">
					<div class="chatrix-card-header">
						<span class="chatrix-card-icon">🎨</span>
						<h3>Website Chat Appearance</h3>
					</div>
					
					<div class="chatrix-appearance-grid">
						<div class="chatrix-appearance-fields">
							<div class="chatrix-field-group">
								<label class="chatrix-label">Custom Chat Logo</label>
								<div class="chatrix-upload-group">
									<input type="text" name="chatrix_custom_logo" id="chatrix_custom_logo" value="<?php echo esc_attr( get_option( 'chatrix_custom_logo' ) ); ?>" class="chatrix-input-premium" />
									<button type="button" class="button chatrix-upload-button-premium">Upload Logo</button>
								</div>
							</div>

							<div class="chatrix-field-group">
								<label class="chatrix-label">Chat Header Title</label>
								<input type="text" name="chatrix_chat_title" value="<?php echo esc_attr( get_option( 'chatrix_chat_title', '155 West' ) ); ?>" class="chatrix-input-premium" placeholder="e.g. Chat with Us" />
							</div>

							<div class="chatrix-field-group">
								<label class="chatrix-label">Chat Sub Heading</label>
								<input type="text" name="chatrix_chat_subheading" value="<?php echo esc_attr( get_option( 'chatrix_chat_subheading', 'We reply immediately' ) ); ?>" class="chatrix-input-premium" placeholder="e.g. We reply immediately" maxlength="40" />
								<p class="chatrix-field-desc">Briefly tell users what to expect (max 40 characters).</p>
							</div>

							<div class="chatrix-field-group">
								<label class="chatrix-label">Brand Primary Color</label>
								<div class="chatrix-color-group">
									<input type="text" name="chatrix_primary_color" id="chatrix_primary_color" value="<?php echo esc_attr( get_option( 'chatrix_primary_color', '#25D366' ) ); ?>" class="chatrix-color-picker" />
									<span class="chatrix-field-desc">The main color for buttons and user bubbles.</span>
								</div>
							</div>
						</div>

						<div class="chatrix-preview-panel">
							<div class="chatrix-preview-header">Live Preview</div>
							<div class="chatrix-preview-container">
								<div class="chatrix-preview-bubble-large" id="chatrix-preview-bubble">
									<img src="<?php echo esc_url( get_option( 'chatrix_custom_logo' ) ?: plugin_dir_url( __FILE__ ) . 'assets/whatsapp-logo.png' ); ?>" id="chatrix-preview-logo">
								</div>
								<div class="chatrix-preview-label">Floating Button</div>
							</div>
						</div>
					</div>
				</div>

				<div class="chatrix-form-footer">
					<?php submit_button( 'Save Changes', 'primary large chatrix-submit-premium' ); ?>
				</div>
			</form>
		</div>
		<?php
	}

	public function chat_dashboard_page_html() {
		global $wpdb;
		
		$messages = wp_cache_get( 'chatrix_dashboard_messages', 'chatrix-web-chat' );
		if ( false === $messages ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$messages = $wpdb->get_results( "SELECT * FROM (SELECT * FROM {$wpdb->prefix}chatrix_messages ORDER BY id DESC LIMIT 500) sub ORDER BY created_at ASC" );
			wp_cache_set( 'chatrix_dashboard_messages', $messages, 'chatrix-web-chat', 300 );
		}
		
		$sessions = array();
		foreach ( $messages as $msg ) {
			$sessions[ $msg->session_id ][] = $msg;
		}

		uasort($sessions, function($a, $b) {
			$last_a = end($a);
			$last_b = end($b);
			return strtotime($last_b->created_at) - strtotime($last_a->created_at);
		});

		// Localize the data for this specific page rather than inline script
		wp_add_inline_script( 'chatrix-admin-js', "
			window.chatrixData = " . wp_json_encode( $sessions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ";
		", 'before' );
		?>
		<div class="wrap chatrix-admin-wrap chatrix-inbox-wrap">
			<div class="chatrix-inbox-header">
				<h1>Chatrix Web Chat Inbox</h1>
				<div class="chatrix-inbox-stats">
					<?php 
					$unread_count = 0;
					foreach($sessions as $s) {
						foreach($s as $m) {
							if ($m->is_read == 0 && $m->message_type === 'user') {
								$unread_count++;
								break;
							}
						}
					}
					?>
					<span class="chatrix-badge-premium"><?php echo esc_html($unread_count); ?> Unread Conversations</span>
				</div>
			</div>
			
			<div class="chatrix-inbox-container-premium">
				<div class="chatrix-sessions-sidebar">
					<div class="chatrix-sidebar-search">
						<input type="text" id="chatrix-inbox-search" placeholder="Search conversations...">
					</div>
					<div class="chatrix-sessions-list-premium">
						<?php if ( $sessions ) : ?>
							<?php foreach ( array_reverse($sessions, true) as $sid => $msgs ) : 
								$last_msg = end($msgs);
								$has_unread = false;
								foreach ($msgs as $m) {
									if ($m->is_read == 0 && $m->message_type === 'user') {
										$has_unread = true;
										break;
									}
								}

								$visitor_name = '';
								foreach ( $msgs as $m ) {
									if ( ! empty( $m->user_name ) && $m->user_name !== 'Admin' ) {
										$visitor_name = $m->user_name;
										break;
									}
								}
								$display_name = ! empty( $visitor_name ) ? $visitor_name : 'Guest';
								$initial = strtoupper(substr($display_name, 0, 1));
								$unread_class = $has_unread ? ' chatrix-unread' : '';
								?>
								<div class="chatrix-session-card<?php echo esc_attr($unread_class); ?>" data-sid="<?php echo esc_attr($sid); ?>">
									<div class="chatrix-session-avatar">
										<span><?php echo esc_html($initial); ?></span>
									</div>
									<div class="chatrix-session-info">
										<div class="chatrix-session-top">
											<span class="chatrix-display-name"><?php echo esc_html($display_name); ?></span>
											<span class="chatrix-msg-time"><?php echo esc_html(mysql2date('H:i', $last_msg->created_at)); ?></span>
										</div>
										<div class="chatrix-session-bottom">
											<span class="chatrix-last-msg-text"><?php echo esc_html(substr($last_msg->message_text, 0, 45)); ?><?php echo strlen($last_msg->message_text) > 45 ? '...' : ''; ?></span>
											<?php if ($has_unread) : ?><div class="chatrix-unread-indicator"></div><?php endif; ?>
										</div>
									</div>
								</div>
							<?php endforeach; ?>
						<?php else : ?>
							<div class="chatrix-empty-state">
								<div class="chatrix-empty-icon">💬</div>
								<p>No active conversations yet.</p>
							</div>
						<?php endif; ?>
					</div>
				</div>
				
				<div class="chatrix-chat-workspace">
					<div id="chatrix-chat-history-container">
						<div id="chatrix-chat-history-content">
							<div class="chatrix-empty-chat-welcome">
								<div class="chatrix-welcome-icon">👋</div>
								<h2>Select a Conversation</h2>
								<p>Choose a customer from the left to start chatting in real-time.</p>
							</div>
						</div>
					</div>
					
					<div class="chatrix-dashboard-reply-area-premium" style="display:none;">
						<div class="chatrix-reply-box-wrapper">
							<textarea id="chatrix-dashboard-reply-input" placeholder="Write your message..."></textarea>
							<button id="chatrix-dashboard-send" class="chatrix-btn-send-premium">
								<svg viewBox="0 0 24 24"><path d="M2.01 21L23 12 2.01 3 2 10l15 2-15 2z"></path></svg>
							</button>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}

new Chatrix_Web_Chat();
