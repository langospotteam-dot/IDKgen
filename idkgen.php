<?php
/*
Plugin Name: IDKgen
Description: Generates unique student IDKs, assigns them on registration, and provides admin management with AJAX regeneration.
Version: 2.0
Author: LangoSpot
*/

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'IDKgenWithGoogleLogin' ) ) {

    class IDKgenWithGoogleLogin {

        private static $instance = null;
        private const META_KEY   = 'student_idk';
        private const LETTERS    = 'ADFHKLMNQTWXYZ';
        private const DIGITS     = '123456789';

        private function __construct() {
            add_action( 'user_register',          [ $this, 'add_student_id_to_user' ],       10, 1 );
            add_action( 'profile_update',         [ $this, 'update_student_idk_if_null' ],   10, 1 );
            add_shortcode( 'show_student_id',     [ $this, 'show_student_id_shortcode' ] );
            add_action( 'wp_enqueue_scripts',     [ $this, 'enqueue_styles' ] );
            add_action( 'admin_menu',             [ $this, 'add_admin_menu' ] );
            add_action( 'admin_enqueue_scripts',  [ $this, 'enqueue_admin_scripts' ] );
            add_action( 'wp_ajax_generate_new_idk', [ $this, 'ajax_generate_new_idk' ] );
        }

        public static function get_instance(): self {
            if ( self::$instance === null ) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        /* ── IDK Generation ───────────────────────────────────────── */

        private function generate_unique_student_idk(): string {
            global $wpdb;

            $letters = str_split( self::LETTERS );
            $digits  = str_split( self::DIGITS );

            for ( $attempt = 0; $attempt < 50; $attempt++ ) {

                // Pick 3 unique letters
                $pool = $letters;
                $chosen = [];
                for ( $i = 0; $i < 3; $i++ ) {
                    $idx       = random_int( 0, count( $pool ) - 1 );
                    $chosen[]  = $pool[ $idx ];
                    array_splice( $pool, $idx, 1 );
                }

                // Pick 2 unique digits
                $pool = $digits;
                for ( $i = 0; $i < 2; $i++ ) {
                    $idx       = random_int( 0, count( $pool ) - 1 );
                    $chosen[]  = $pool[ $idx ];
                    array_splice( $pool, $idx, 1 );
                }

                $candidate = implode( '', $chosen );

                $exists = $wpdb->get_var( $wpdb->prepare(
                    "SELECT meta_value FROM {$wpdb->usermeta}
                     WHERE meta_key = %s AND meta_value = %s LIMIT 1",
                    self::META_KEY, $candidate
                ) );

                if ( ! $exists ) return $candidate;
            }

            // Theoretically unreachable (~26 K combinations); abort cleanly.
            wp_die( 'IDKgen: Could not generate a unique IDK after 50 attempts.' );
        }

        private function is_valid_idk( string $idk ): bool {
            return (bool) preg_match( '/^[ADFHKLMNQTWXYZ]{3}[1-9]{2}$/', $idk );
        }

        /* ── WordPress Hooks ──────────────────────────────────────── */

        public function add_student_id_to_user( int $user_id ): void {
            update_user_meta( $user_id, self::META_KEY, $this->generate_unique_student_idk() );
        }

        public function update_student_idk_if_null( int $user_id ): void {
            if ( empty( get_user_meta( $user_id, self::META_KEY, true ) ) ) {
                update_user_meta( $user_id, self::META_KEY, $this->generate_unique_student_idk() );
            }
        }

        public function show_student_id_shortcode(): string {
            if ( ! is_user_logged_in() ) {
                return '<div class="student-idk">تحتاج إلى تسجيل الدخول لرؤية مفتاحك الرقمي.</div>';
            }
            $idk = get_user_meta( get_current_user_id(), self::META_KEY, true );
            $content = $idk ? esc_html( $idk ) : 'لم يتم العثور على المفتاح الرقمي.';
            return '<div class="student-idk">' . $content . '</div>';
        }

        public function enqueue_styles(): void {
            global $post;
            // Only load on pages that actually use the shortcode.
            if ( ! is_a( $post, 'WP_Post' ) || ! has_shortcode( $post->post_content, 'show_student_id' ) ) {
                return;
            }
            wp_enqueue_style( 'idkgen-almarai-font',
                'https://fonts.googleapis.com/css2?family=Almarai:wght@400;700&display=swap',
                [], null
            );
            wp_add_inline_style( 'idkgen-almarai-font',
                '.student-idk{font-family:"Almarai",sans-serif;font-size:28px;}'
            );
        }

        public function enqueue_admin_scripts( string $hook ): void {
            if ( $hook !== 'toplevel_page_student-idk-management' ) return;
            wp_enqueue_script(
                'idkgen-admin',
                plugin_dir_url( __FILE__ ) . 'idkgen-admin.js',
                [ 'jquery' ], '2.0', true
            );
            wp_localize_script( 'idkgen-admin', 'IDKgen', [
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'nonce'    => wp_create_nonce( 'idkgen_generate_ajax' ),
            ] );
        }

        /* ── AJAX Handler ─────────────────────────────────────────── */

        public function ajax_generate_new_idk(): void {
            check_ajax_referer( 'idkgen_generate_ajax', 'nonce' );
            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( 'Unauthorized.', 403 );
            }
            $user_id = intval( $_POST['user_id'] ?? 0 );
            if ( ! $user_id || ! get_userdata( $user_id ) ) {
                wp_send_json_error( 'Invalid user.' );
            }
            $new_idk = $this->generate_unique_student_idk();
            update_user_meta( $user_id, self::META_KEY, $new_idk );
            wp_send_json_success( [ 'new_idk' => $new_idk ] );
        }

        /* ── Admin Menu ───────────────────────────────────────────── */

        public function add_admin_menu(): void {
            add_menu_page(
                'Student IDK Management',
                'Student IDK',
                'manage_options',
                'student-idk-management',
                [ $this, 'admin_page_content' ],
                'dashicons-admin-users',
                6
            );
        }

        public function admin_page_content(): void {
            if ( ! current_user_can( 'manage_options' ) ) return;

            // Handle manual IDK update (form POST).
            if ( isset( $_POST['update_student_idk'] )
                && check_admin_referer( 'update_student_idk_action', 'update_student_idk_nonce' ) ) {

                $user_id = intval( $_POST['user_id'] );
                $new_idk = sanitize_text_field( $_POST['new_student_idk'] );

                if ( $this->is_valid_idk( $new_idk ) ) {
                    update_user_meta( $user_id, self::META_KEY, $new_idk );
                    echo '<div class="notice notice-success"><p>Student IDK updated successfully.</p></div>';
                } else {
                    echo '<div class="notice notice-error"><p>Invalid IDK format. Expected 3 letters from <code>ADFHKLMNQTWXYZ</code> followed by 2 non-zero digits (e.g. <code>ADK37</code>).</p></div>';
                }
            }

            // Single WP_User_Query — no N+1, roles included in result objects.
            $user_query = new WP_User_Query( [
                'meta_key'     => self::META_KEY,
                'meta_compare' => 'EXISTS',
                'orderby'      => 'ID',
                'order'        => 'ASC',
            ] );
            $users = $user_query->get_results();
            ?>
            <div class="wrap">
              <h1>Student IDK Management</h1>
              <table class="widefat fixed" cellspacing="0">
                <thead>
                  <tr>
                    <th>User ID</th>
                    <th>Username</th>
                    <th>Display Name</th>
                    <th>Role</th>
                    <th>Student IDK</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                <?php if ( $users ) : foreach ( $users as $user ) :
                    $idk = get_user_meta( $user->ID, self::META_KEY, true );
                ?>
                  <tr>
                    <td><?= esc_html( $user->ID ) ?></td>
                    <td><?= esc_html( $user->user_login ) ?></td>
                    <td><?= esc_html( $user->display_name ) ?></td>
                    <td><?= esc_html( implode( ', ', $user->roles ) ) ?></td>
                    <td><?= esc_html( $idk ) ?></td>
                    <td>
                      <form method="post" style="display:inline-block;margin-inline-end:10px;">
                        <?php wp_nonce_field( 'update_student_idk_action', 'update_student_idk_nonce', false ); ?>
                        <input type="hidden" name="user_id"         value="<?= esc_attr( $user->ID ) ?>">
                        <input type="text"   name="new_student_idk" value="<?= esc_attr( $idk ) ?>">
                        <input type="submit" name="update_student_idk" value="Update">
                      </form>
                      <button class="button generate-idk" data-userid="<?= esc_attr( $user->ID ) ?>">
                        Generate New IDK
                      </button>
                    </td>
                  </tr>
                <?php endforeach; else : ?>
                  <tr><td colspan="6">No student IDs found.</td></tr>
                <?php endif; ?>
                </tbody>
              </table>
            </div>
            <?php
        }
    }

    IDKgenWithGoogleLogin::get_instance();
}
