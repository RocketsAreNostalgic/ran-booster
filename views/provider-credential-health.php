<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Locals are supplied by the owning Core renderer.
/** @var string $credential_health_id */
/** @var string|null $credential_validation_message */
/** @var string|null $credential_validation_error */

defined( 'ABSPATH' ) || exit;

$credential_validation_intent = null !== $credential_validation_error ? 'error' : 'success';
?>
<div id="<?php echo esc_attr( 'ran-booster-credential-validation-error-' . $credential_health_id ); ?>" class="ran-booster-credential-health" data-ran-booster-admin-mutation-error tabindex="-1">
	<?php
	$credential_validation_hidden = null === $credential_validation_error && null === $credential_validation_message;
	\RAN\Admin\Component\AdminNotice::print(
		$credential_validation_intent,
		'<p data-ran-booster-credential-result class="' . esc_attr( null !== $credential_validation_error ? 'ran-booster-credential-health__error' : 'ran-booster-credential-health__success' ) . '"' . ( $credential_validation_hidden ? ' hidden' : '' ) . '>' . esc_html( $credential_validation_error ?? $credential_validation_message ?? '' ) . '</p>',
		array(
			'attributes' => array(
				'hidden'            => $credential_validation_hidden,
				'data-feedback-key' => null !== $credential_validation_error ? 'credential_validation_error' : null,
				'role'              => null !== $credential_validation_error ? 'alert' : ( null !== $credential_validation_message ? 'status' : null ),
			),
		)
	);
	?>
</div>
