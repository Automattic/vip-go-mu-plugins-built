<?php
/**
 * Connection wizard template for the Gist Answers plugin.
 *
 * @package GistAnswers
 */

namespace GistAnswers;

use GistAnswers\Plugin\CommonMain;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- These are not global variables; they are namespaced to GistAnswers within this template only.
$source = strval( $source ?? '' );

$wizard_content_data = is_object( $wizard_content_data ?? null ) ? $wizard_content_data : (object) array();
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited

?>

<div
	class="gist-answers-connection-wizard gist-answers-connection-wizard-<?php echo esc_attr( $source ); ?>"
	data-show-wizard="<?php echo esc_attr( ( $wizard_content_data->show_wizard ?? false ) ? 1 : 0 ); ?>"
>
	<div class="gist-answers-connection-wizard-inner">
		<?php
		if ( ! empty( $wizard_content_data->message ?? '' ) && in_array(
			$wizard_content_data->status ?? '',
			array(
				'error',
				'warning',
			),
			true
		) ) :
			?>
			<div class="gist-answers-connection-wizard-<?php echo esc_attr( $wizard_content_data->status ); ?>">
				<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
					<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/>
					<path d="M12 9v4"/>
					<path d="M12 17h.01"/>
				</svg>

				<span><?php echo wp_kses_post( $wizard_content_data->message ); ?></span>
			</div><!-- .gist-answers-connection-wizard-<?php echo esc_attr( $wizard_content_data->status ); ?> -->
		<?php endif; ?>

		<?php if ( ! ( $wizard_content_data->hide_connection_form ?? false ) ) : ?>
			<div class="gist-answers-connection-wizard-intro">
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							// translators: %1$s is a link to the Gist partner click-through agreement, %2$s is a link to the "Getting Started" steps of the Gist user guide.
							__( 'If you haven\'t requested an API key from Gist yet, request one through our %1$s. To learn more first, see our %2$s.', 'gist-answers' ),
							'<a href="https://gist.ai/support/ga/wpnewpartner" target="_blank" rel="noopener noreferrer">' . esc_html__( 'partner click-through agreement', 'gist-answers' ) . '</a>',
							'<a href="https://gist.ai/support/ga/wpuserguide#getting-started" target="_blank" rel="noopener noreferrer">' . esc_html__( '"Getting Started" steps', 'gist-answers' ) . '</a>',
						),
					);
					?>
				</p>

				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							// translators: %1$s is the email address API keys are sent from, %2$s is a mailto link to the Gist Answers support email address.
							__( 'If you already requested an API key but haven\'t received it from %1$s, contact %2$s.', 'gist-answers' ),
							'answers@gist.ai',
							CommonMain::get_api_contact_mailto_link(),
						),
					);
					?>
				</p>

				<p><?php esc_html_e( 'Once you have your API key, enter it in the field below.', 'gist-answers' ); ?></p>
			</div><!-- .gist-answers-connection-wizard-intro -->

			<?php require GIST_ANSWERS_PLUGIN_DIR . 'templates/forms/gist-connection.php'; ?>
		<?php endif; ?>
	</div><!-- .gist-answers-connection-wizard-inner -->

	<?php if ( $wizard_content_data->can_hide_wizard ?? false ) : ?>
		<script>
			document.addEventListener('DOMContentLoaded', function() {
				setTimeout(function() {
					window.gistAnswersAdmin.hideConnectionWizard();
				}, 1500);
			});
		</script>
	<?php endif; ?>
</div><!-- .gist-answers-connection-wizard -->
