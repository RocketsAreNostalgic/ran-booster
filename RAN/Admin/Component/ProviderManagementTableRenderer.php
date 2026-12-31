<?php

declare(strict_types=1);

namespace RAN\Admin\Component;

use Closure;
use InvalidArgumentException;

/**
 * Renders the shared provider credential and webhook-secret list structure.
 *
 * The renderer owns only the bounded table schema and pagination chrome.
 * Callers retain responsibility for each cell's escaped semantic content,
 * actions, forms and nonces.
 *
 * Each record is its own row group: the summary row and, when the caller
 * reports them, a full-width result row and/or details disclosure row.
 * Striping and dividers follow the groups, so a hidden result row never
 * shifts them.
 */
final class ProviderManagementTableRenderer {

	public const ACCESS  = 'access';
	public const WEBHOOK = 'webhook';

	/**
	 * @param list<array<string, mixed>> $rows
	 * @param Closure(array<string, mixed>, string): void $render_cell
	 * @param array<string,string> $sort_urls
	 * @param array{
	 *     item_count_label: string,
	 *     page_label: string,
	 *     current: int,
	 *     pages: int,
	 *     per_page: int,
	 *     action_url: string,
	 *     hidden_fields: array<string, scalar>,
	 *     previous_url: string,
	 *     next_url: string,
	 *     page_size?: bool
	 * } $pagination
	 * @param (Closure(array<string, mixed>): ?bool)|null $result_visibility
	 *        Whether a record has a result row: null prints none, false
	 *        prints it hidden and true prints it visible. Its content comes
	 *        from $render_cell with the 'result' key.
	 * @param (Closure(): void)|null $render_toolbar Prints the collection's
	 *        search and filter controls into the frame's toolbar.
	 * @param (Closure(array<string, mixed>): bool)|null $has_details
	 *        Whether a record emits a full-width details row below the
	 *        summary and optional result rows. Its content comes from
	 *        $render_cell with the 'details' key.
	 */
	public function render(
		string $type,
		array $rows,
		string $empty_message,
		Closure $render_cell,
		array $sort_urls,
		array $pagination,
		?Closure $result_visibility = null,
		?Closure $render_toolbar = null,
		?Closure $has_details = null
	): void {
		$columns     = $this->columns( $type );
		$table_label = self::ACCESS === $type ? __( 'Credentials', 'ran-booster' ) : __( 'Webhook secrets', 'ran-booster' );
		?>
		<div class="ran-booster-collection">
		<?php if ( null !== $render_toolbar ) { ?>
			<div class="ran-booster-collection__toolbar"><?php $render_toolbar(); ?></div>
		<?php } ?>
		<div class="ran-booster-data-table-wrap" role="region" tabindex="0" aria-label="<?php echo esc_attr( $table_label ); ?>">
		<table class="ran-booster-data-table ran-booster-provider-management-table ran-booster-provider-management-table--<?php echo esc_attr( $type ); ?>">
			<caption class="screen-reader-text"><?php echo esc_html( $table_label ); ?></caption>
			<thead>
				<tr>
					<?php foreach ( $columns as $column ) { ?>
						<th scope="col">
							<?php if ( null === $column['sort'] ) { ?>
								<span class="screen-reader-text"><?php echo esc_html( $column['label'] ); ?></span>
							<?php } else { ?>
								<a href="<?php echo esc_url( $sort_urls[ $column['sort'] ] ?? '' ); ?>"><?php echo esc_html( $column['label'] ); ?></a>
							<?php } ?>
						</th>
					<?php } ?>
				</tr>
			</thead>
			<?php if ( array() === $rows ) { ?>
				<tbody class="ran-booster-provider-management-table__empty">
					<tr><td colspan="<?php echo esc_attr( (string) count( $columns ) ); ?>"><?php echo esc_html( $empty_message ); ?></td></tr>
				</tbody>
			<?php } ?>
			<?php foreach ( $rows as $row ) { ?>
				<?php
				$result_visible = null === $result_visibility ? null : $result_visibility( $row );
				$shows_details  = null !== $has_details && $has_details( $row );
				?>
				<tbody>
					<tr>
						<?php foreach ( $columns as $column ) { ?>
							<?php if ( $column['actions'] ) { ?>
								<td class="ran-booster-provider-management-table__actions" data-label="<?php echo esc_attr( $column['label'] ); ?>"><div class="ran-booster-actions"><?php $render_cell( $row, $column['key'] ); ?></div></td>
							<?php } else { ?>
								<td data-label="<?php echo esc_attr( $column['label'] ); ?>"><?php $render_cell( $row, $column['key'] ); ?></td>
							<?php } ?>
						<?php } ?>
					</tr>
					<?php if ( null !== $result_visible ) { ?>
						<tr class="ran-booster-provider-management-table__result"<?php echo $result_visible ? '' : ' hidden'; ?>><td colspan="<?php echo esc_attr( (string) count( $columns ) ); ?>" class="ran-booster-provider-management-table__result-cell"><?php $render_cell( $row, 'result' ); ?></td></tr>
					<?php } ?>
					<?php if ( $shows_details ) { ?>
						<tr class="ran-booster-provider-management-table__details"><td colspan="<?php echo esc_attr( (string) count( $columns ) ); ?>" class="ran-booster-provider-management-table__details-cell"><?php $render_cell( $row, 'details' ); ?></td></tr>
					<?php } ?>
				</tbody>
			<?php } ?>
		</table>
		</div>
		<?php
		$this->render_pagination( $type, $pagination );
		?>
		</div>
		<?php
	}

	/**
	 * @return list<array{key: string, label: string, sort: ?string, actions: bool}>
	 */
	private function columns( string $type ): array {
		if ( self::ACCESS === $type ) {
			return array(
				array(
					'key'     => 'name',
					'label'   => __( 'Name', 'ran-booster' ),
					'sort'    => 'name',
					'actions' => false,
				),
				array(
					'key'     => 'kind',
					'label'   => __( 'Type', 'ran-booster' ),
					'sort'    => 'kind',
					'actions' => false,
				),
				array(
					'key'     => 'scope',
					'label'   => __( 'Scope', 'ran-booster' ),
					'sort'    => 'scope',
					'actions' => false,
				),
				array(
					'key'     => 'usage',
					'label'   => __( 'Used by', 'ran-booster' ),
					'sort'    => 'usage',
					'actions' => false,
				),
				array(
					'key'     => 'health',
					'label'   => __( 'Health', 'ran-booster' ),
					'sort'    => 'health',
					'actions' => false,
				),
				array(
					'key'     => 'actions',
					'label'   => __( 'Actions', 'ran-booster' ),
					'sort'    => null,
					'actions' => true,
				),
			);
		}

		if ( self::WEBHOOK === $type ) {
			return array(
				array(
					'key'     => 'name',
					'label'   => __( 'Name', 'ran-booster' ),
					'sort'    => 'name',
					'actions' => false,
				),
				array(
					'key'     => 'scope',
					'label'   => __( 'Scope', 'ran-booster' ),
					'sort'    => 'scope',
					'actions' => false,
				),
				array(
					'key'     => 'usage',
					'label'   => __( 'Used by', 'ran-booster' ),
					'sort'    => 'usage',
					'actions' => false,
				),
				array(
					'key'     => 'health',
					'label'   => __( 'Health', 'ran-booster' ),
					'sort'    => 'health',
					'actions' => false,
				),
				array(
					'key'     => 'actions',
					'label'   => __( 'Actions', 'ran-booster' ),
					'sort'    => null,
					'actions' => true,
				),
			);
		}

		throw new InvalidArgumentException( 'Provider management tables require a supported type.' );
	}

	/**
	 * @param array{
	 *     item_count_label: string,
	 *     page_label: string,
	 *     current: int,
	 *     pages: int,
	 *     per_page: int,
	 *     action_url: string,
	 *     hidden_fields: array<string, scalar>,
	 *     previous_url: string,
	 *     next_url: string,
	 *     page_size?: bool
	 * } $pagination
	 */
	private function render_pagination( string $type, array $pagination ): void {
		$page_size_id = self::ACCESS === $type
			? 'ran-booster-credential-page-size'
			: 'ran-booster-secret-page-size';
		$current      = max( 1, $pagination['current'] );
		$pages        = max( 1, $pagination['pages'] );
		?>
		<div class="ran-booster-provider-table-navigation">
			<span><?php echo esc_html( $pagination['item_count_label'] ); ?></span>
			<div>
				<?php if ( $pagination['page_size'] ?? true ) { ?>
					<label for="<?php echo esc_attr( $page_size_id ); ?>"><?php esc_html_e( 'Rows', 'ran-booster' ); ?></label>
					<form method="get" action="<?php echo esc_url( $pagination['action_url'] ); ?>" class="ran-booster-inline-form">
						<?php foreach ( $pagination['hidden_fields'] as $name => $value ) { ?>
							<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
						<?php } ?>
						<select id="<?php echo esc_attr( $page_size_id ); ?>" name="per_page" data-ran-booster-auto-submit>
							<option value="20" <?php selected( 20, $pagination['per_page'] ); ?>>20</option>
							<option value="50" <?php selected( 50, $pagination['per_page'] ); ?>>50</option>
						</select>
						<button type="submit" class="<?php echo esc_attr( ButtonClasses::for( 'neutral', 'outline', true ) . ' screen-reader-text' ); ?>"><?php esc_html_e( 'Apply', 'ran-booster' ); ?></button>
					</form>
				<?php } ?>
				<?php if ( $pages > 1 ) { ?>
					<?php $this->render_page_control( true, $current > 1 ? $pagination['previous_url'] : null ); ?>
					<span><?php echo esc_html( $pagination['page_label'] ); ?></span>
					<?php $this->render_page_control( false, $current < $pages ? $pagination['next_url'] : null ); ?>
				<?php } ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Print the shared GET filter and search toolbar for provider credential and signing-secret tables.
	 *
	 * @param array<string, mixed>                                                                                             $list_state
	 * @param list<array{id: string, name: string, label: string, all_label: string, selected: string, options: array<string, string>}> $selects
	 * @param array{id: string, label: string, placeholder: string, value: string}                                             $search
	 */
	public static function print_filter_toolbar(
		string $action_url,
		string $provider_code,
		string $view,
		array $list_state,
		array $selects,
		array $search
	): void {
		?>
		<form class="ran-booster-provider-list-controls" method="get" action="<?php echo esc_url( $action_url ); ?>">
			<input type="hidden" name="page" value="ran-booster"><input type="hidden" name="tab" value="<?php echo esc_attr( $provider_code ); ?>"><input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>">
			<input type="hidden" name="orderby" value="<?php echo esc_attr( (string) ( $list_state['orderby'] ?? 'name' ) ); ?>"><input type="hidden" name="order" value="<?php echo esc_attr( (string) ( $list_state['order'] ?? 'asc' ) ); ?>"><input type="hidden" name="per_page" value="<?php echo esc_attr( (string) ( $list_state['per_page'] ?? 20 ) ); ?>">
			<div>
				<?php foreach ( $selects as $select ) { ?>
					<label class="screen-reader-text" for="<?php echo esc_attr( $select['id'] ); ?>"><?php echo esc_html( $select['label'] ); ?></label>
					<select id="<?php echo esc_attr( $select['id'] ); ?>" name="<?php echo esc_attr( $select['name'] ); ?>">
						<option value=""><?php echo esc_html( $select['all_label'] ); ?></option>
						<?php foreach ( $select['options'] as $option_value => $option_label ) { ?>
							<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php selected( (string) $option_value, $select['selected'] ); ?>><?php echo esc_html( $option_label ); ?></option>
						<?php } ?>
					</select>
				<?php } ?>
			</div>
			<div><label class="screen-reader-text" for="<?php echo esc_attr( $search['id'] ); ?>"><?php echo esc_html( $search['label'] ); ?></label><input id="<?php echo esc_attr( $search['id'] ); ?>" type="search" name="s" value="<?php echo esc_attr( $search['value'] ); ?>" placeholder="<?php echo esc_attr( $search['placeholder'] ); ?>"><button class="<?php echo esc_attr( ButtonClasses::for( 'neutral', 'outline' ) ); ?>" type="submit"><?php esc_html_e( 'Search', 'ran-booster' ); ?></button></div>
		</form>
		<?php
	}

	private function render_page_control( bool $previous, ?string $url ): void {
		if ( null === $url ) {
			?>
			<span role="link" aria-disabled="true" class="<?php echo esc_attr( ButtonClasses::for( 'neutral', 'outline' ) . ' ran-booster-provider-table-navigation__page-control' ); ?>">
			<?php
		} else {
			?>
			<a href="<?php echo esc_url( $url ); ?>" class="<?php echo esc_attr( ButtonClasses::for( 'neutral', 'outline', false, true ) . ' ran-booster-provider-table-navigation__page-control' ); ?>">
			<?php
		}
		?>
			<?php AdminIcon::print( $previous ? 'chevron-left' : 'chevron-right', '', 16 ); ?>
			<span class="screen-reader-text"><?php echo $previous ? esc_html__( 'Previous page', 'ran-booster' ) : esc_html__( 'Next page', 'ran-booster' ); ?></span>
		<?php
		echo null === $url ? '</span>' : '</a>';
	}
}
