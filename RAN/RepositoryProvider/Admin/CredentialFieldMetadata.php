<?php
/**
 * Declares one provider-owned non-secret credential configuration field.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\RepositoryProvider\Admin;

use InvalidArgumentException;

/**
 * Immutable metadata for one non-secret credential configuration input rendered by Core.
 *
 * Fields marked `$host_determining` identify values that determine a provider's API host;
 * changing any such field on a saved credential refuses secret retention until a secret is re-entered.
 * `'url'` fields default to host-determining unless explicitly set to `false`.
 */
final readonly class CredentialFieldMetadata {

	private const TYPES = array( 'text', 'email', 'url' );
	public string $key;
	public string $label;
	public string $placeholder;
	public string $description;
	public bool $host_determining;

	public function __construct(
		string $key,
		string $label,
		public string $type = 'text',
		public bool $required = false,
		string $placeholder = '',
		string $description = '',
		?bool $host_determining = null
	) {
		$key         = MetadataRules::identifier( $key );
		$label       = MetadataRules::required_text( $label, MetadataRules::LABEL_LENGTH );
		$placeholder = MetadataRules::optional_text( $placeholder, MetadataRules::DETAIL_LENGTH );
		$description = MetadataRules::optional_text( $description, MetadataRules::DETAIL_LENGTH );

		if ( ! in_array( $this->type, self::TYPES, true ) ) {
			throw new InvalidArgumentException( 'Credential field types must be text, email or url.' );
		}

		$this->key              = $key;
		$this->label            = $label;
		$this->placeholder      = $placeholder;
		$this->description      = $description;
		$this->host_determining = $host_determining ?? ( 'url' === $this->type );
	}
}
