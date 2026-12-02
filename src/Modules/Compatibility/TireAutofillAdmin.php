<?php
/**
 * Admin UI tab for TireAutofillService inside Productos > Compatibilidad.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Compatibility;

use Motored\Core\Admin\Ui;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the dry-run preview table, kit-enrichment indicators and Action Scheduler batch controls
 * using Admin\Ui and the shared motored-admin.css stylesheet only.
 */
final class TireAutofillAdmin {

	public const TAB    = 'autofill';
	public const ACTION = 'motored_compat_autofill';
	public const NONCE  = '_motored_autofill_nonce';

	// Keep the editable form below PHP's usual max_input_vars limit, including kit fields.
	private const PAGE_LIMIT = 30;

	/**
	 * Registers the tab and POST handler (admin only).
	 */
	public function register(): void {
		add_filter( 'motored_compat_admin_tabs', array( $this, 'register_tab' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_post' ) );
	}

	/**
	 * Adds the "Auto-fill" tab to Productos > Compatibilidad.
	 *
	 * @param array<string,mixed> $tabs Existing extra tabs.
	 * @return array<string,mixed>
	 */
	public function register_tab( array $tabs ): array {
		$tabs[ self::TAB ] = array(
			'label'    => __( 'Auto-fill sheets', 'motored-core' ),
			'callback' => array( $this, 'render_tab' ),
		);
		return $tabs;
	}

	/**
	 * Handles admin-post actions (schedule high-confidence batch, apply selected rows, step or clear job).
	 */
	public function handle_post(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'motored-core' ), 403 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified by wp_verify_nonce().
		$nonce = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wp_die( esc_html__( 'Invalid request.', 'motored-core' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$op = isset( $_POST['op'] ) && is_string( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$filter = isset( $_POST['filter'] ) && is_string( $_POST['filter'] ) ? sanitize_key( wp_unslash( $_POST['filter'] ) ) : 'ready';

		$notice_code = 'done';
		$notice_n    = 0;

		if ( 'clear_job' === $op ) {
			$notice_code = TireAutofillService::clear_job() ? 'cleared' : 'busy';
		} elseif ( 'step_batch' === $op ) {
			$job         = TireAutofillService::process_next_batch();
			$notice_code = 'busy' === ( $job['status'] ?? '' ) ? 'busy' : 'stepped';
			$notice_n    = is_array( $job ) ? (int) ( $job['applied'] ?? 0 ) : 0;
		} elseif ( 'apply_ready' === $op ) {
			$analysis = TireAutofillService::analyze_catalog( true );
			$entries  = array();
			foreach ( $analysis['items'] as $row ) {
				if ( 'ready' === $row['bucket'] ) {
					$entries[] = array(
						'id'    => (int) $row['id'],
						'kind'  => (string) $row['kind'],
						'input' => (array) $row['input'],
					);
				}
			}
			$job         = TireAutofillService::schedule_job( $entries, false );
			$notice_code = in_array( $job['status'] ?? '', array( 'busy', 'stale' ), true ) ? 'busy' : ( 'running' === ( $job['status'] ?? '' ) ? 'scheduled' : 'applied' );
			$notice_n    = count( $entries );
		} elseif ( 'apply_selected' === $op ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; each element sanitized below.
			$raw_ids = isset( $_POST['selected_ids'] ) && is_array( $_POST['selected_ids'] ) ? wp_unslash( $_POST['selected_ids'] ) : array();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; each value sanitized below.
			$raw_pos = isset( $_POST['pos_override'] ) && is_array( $_POST['pos_override'] ) ? wp_unslash( $_POST['pos_override'] ) : array();
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; each allowed value is sanitized below.
			$raw_overrides = isset( $_POST['spec_override'] ) && is_array( $_POST['spec_override'] ) ? wp_unslash( $_POST['spec_override'] ) : array();

			$wanted = array();
			foreach ( $raw_ids as $rid ) {
				$id = (int) $rid;
				if ( $id > 0 ) {
					$wanted[ $id ] = true;
				}
			}

			$analysis = TireAutofillService::analyze_catalog( true );
			$entries  = array();
			foreach ( $analysis['items'] as $row ) {
				$pid = (int) $row['id'];
				if ( ! isset( $wanted[ $pid ] ) || 'parsed' !== ( $row['status'] ?? '' ) ) {
					continue;
				}
				$input  = is_array( $row['input'] ?? null ) ? $row['input'] : array();
				$is_kit = 'kit' === ( $row['kind'] ?? '' );
				$values = $raw_overrides[ $pid ] ?? null;
				if ( ! is_array( $values ) ) {
					continue;
				}
				foreach ( self::editable_keys( $is_kit ) as $key ) {
					if ( ! isset( $values[ $key ] ) || ! is_string( $values[ $key ] ) ) {
						continue 2; // Do not apply incomplete or truncated forms.
					}
					$input[ $key ] = sanitize_text_field( $values[ $key ] );
				}
				if ( ! self::valid_choices( $input, $is_kit ) ) {
					continue;
				}
				if ( isset( $raw_pos[ $pid ] ) && is_string( $raw_pos[ $pid ] ) ) {
					$override = TireSpecs::normalize_position( sanitize_key( $raw_pos[ $pid ] ) );
					if ( ! $is_kit ) {
						$input['position'] = $override;
					}
				} elseif ( ! $is_kit ) {
					continue;
				}
				$plan = TireAttributePlan::build( $input );
				if ( ! empty( $plan['errors'] ) ) {
					continue;
				}
				$entries[] = array(
					'id'    => $pid,
					'kind'  => (string) $row['kind'],
					'input' => $input,
				);
			}
			$job         = TireAutofillService::schedule_job( $entries, false );
			$notice_code = in_array( $job['status'] ?? '', array( 'busy', 'stale' ), true ) ? 'busy' : ( 'running' === ( $job['status'] ?? '' ) ? 'scheduled' : 'applied' );
			$notice_n    = count( $entries );
		}

		$redirect = add_query_arg(
			array(
				'post_type' => 'product',
				'page'      => CompatibilityAdmin::PAGE,
				'tab'       => self::TAB,
				'filter'    => $filter,
				'af_notice' => $notice_code,
				'af_n'      => $notice_n,
			),
			admin_url( 'edit.php' )
		);
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Renders the Auto-fill preview and batch controls tab.
	 */
	public function render_tab(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view filters.
		$filter    = isset( $_GET['filter'] ) && is_string( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'ready';
		$af_notice = isset( $_GET['af_notice'] ) && is_string( $_GET['af_notice'] ) ? sanitize_key( wp_unslash( $_GET['af_notice'] ) ) : '';
		$af_n      = isset( $_GET['af_n'] ) ? (int) $_GET['af_n'] : 0;
		$paged     = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $filter, array( 'ready', 'review', 'kits', 'already_filled', 'skipped' ), true ) ) {
			$filter = 'ready';
		}

		$this->render_action_notice( $af_notice, $af_n );
		$this->render_job_box( $filter );

		$analysis = TireAutofillService::analyze_catalog( true );
		$counts   = $analysis['counts'];
		$base_url = add_query_arg(
			array(
				'post_type' => 'product',
				'page'      => CompatibilityAdmin::PAGE,
				'tab'       => self::TAB,
			),
			admin_url( 'edit.php' )
		);

		Ui::box_open();
		echo '<div class="motored-box__head">';
		echo '<h2 class="motored-box__title">' . esc_html__( 'Auto-fill technical sheets from product titles', 'motored-core' ) . '</h2>';
		if ( $counts['ready'] > 0 ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="motored-actions">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			echo '<input type="hidden" name="op" value="apply_ready" />';
			echo '<input type="hidden" name="filter" value="' . esc_attr( $filter ) . '" />';
			wp_nonce_field( self::ACTION, self::NONCE );
			echo '<button type="submit" class="button button-primary">' . esc_html(
				sprintf(
					/* translators: %d: number of high-confidence products ready to fill. */
					__( 'Apply all high-confidence (%d)', 'motored-core' ),
					$counts['ready']
				)
			) . '</button>';
			echo '</form>';
		}
		echo '</div>';

		echo '<p class="description">' . esc_html__( 'Analyzes published simple products without existing tire attributes. Review and edit the detected values before applying selected products. Products with existing tire attributes or a kit sheet are never overwritten. Prices, stock, titles, slugs and SEO metadata are not modified.', 'motored-core' ) . '</p>';

		echo '<div class="motored-box__stats">';
		$stat_links = array(
			'ready'          => array(
				'label' => __( 'Ready (high confidence)', 'motored-core' ),
				'val'   => $counts['ready'],
			),
			'review'         => array(
				'label' => __( 'Needs review', 'motored-core' ),
				'val'   => $counts['review'],
			),
			'kits'           => array(
				'label' => __( 'Kits (enriched / partial / title only)', 'motored-core' ),
				'val'   => $counts['kits_enriched'] . ' / ' . $counts['kits_partial'] . ' / ' . $counts['kits_plain'],
			),
			'already_filled' => array(
				'label' => __( 'Already filled (untouched)', 'motored-core' ),
				'val'   => $counts['already_filled'],
			),
			'skipped'        => array(
				'label' => __( 'Ignored (non-tires / no size)', 'motored-core' ),
				'val'   => $counts['skipped'],
			),
		);
		foreach ( $stat_links as $key => $info ) {
			$url = add_query_arg( 'filter', $key, $base_url );
			echo '<a class="motored-box__stat" href="' . esc_url( $url ) . '"><strong>' . esc_html( (string) $info['val'] ) . '</strong><span>' . esc_html( $info['label'] ) . '</span></a>';
		}
		echo '</div>';
		Ui::box_close();

		$filtered = array();
		foreach ( $analysis['items'] as $row ) {
			$row_bucket = (string) ( $row['bucket'] ?? '' );
			if ( 'kits' === $filter ) {
				if ( 'kit' === ( $row['kind'] ?? '' ) && 'parsed' === ( $row['status'] ?? '' ) ) {
					$filtered[] = $row;
				}
			} elseif ( $row_bucket === $filter ) {
				$filtered[] = $row;
			}
		}

		$total_rows  = count( $filtered );
		$total_pages = max( 1, (int) ceil( $total_rows / self::PAGE_LIMIT ) );
		$paged       = min( $paged, $total_pages );
		$slice       = array_slice( $filtered, ( $paged - 1 ) * self::PAGE_LIMIT, self::PAGE_LIMIT );
		$editable    = in_array( $filter, array( 'ready', 'review', 'kits' ), true );

		Ui::box_open();
		if ( empty( $slice ) ) {
			echo '<p class="description">' . esc_html__( 'No products in this view.', 'motored-core' ) . '</p>';
			Ui::box_close();
			return;
		}

		if ( $editable ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			echo '<input type="hidden" name="op" value="apply_selected" />';
			echo '<input type="hidden" name="filter" value="' . esc_attr( $filter ) . '" />';
			wp_nonce_field( self::ACTION, self::NONCE );
		}

		Ui::table_open( false, true );
		if ( $editable ) {
			Ui::table_head(
				array(
					__( 'Select', 'motored-core' )         => 'xs',
					__( 'Product', 'motored-core' )        => 'grow',
					__( 'Position', 'motored-core' )       => 'sm',
					__( 'Detected specs', 'motored-core' ) => 'lg',
					__( 'Model', 'motored-core' )          => 'md',
					__( 'Confidence / source', 'motored-core' ) => 'md',
				)
			);
		} else {
			Ui::table_head(
				array(
					__( 'Product', 'motored-core' ) => 'grow',
					__( 'Brand', 'motored-core' )   => 'md',
					__( 'Status', 'motored-core' )  => 'md',
				)
			);
		}

		echo '<tbody>';
		foreach ( $slice as $row ) {
			$pid      = (int) $row['id'];
			$edit_url = get_edit_post_link( $pid, '' );
			$edit_url = is_string( $edit_url ) ? $edit_url : '#';

			echo '<tr>';
			if ( $editable ) {
				$checked = 'ready' === $row['bucket'] ? ' checked="checked"' : '';
				echo '<td class="motored-cell-center"><input type="checkbox" name="selected_ids[]" value="' . esc_attr( (string) $pid ) . '"' . $checked . ' /></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static checked attribute.
			}

			echo '<td><a href="' . esc_url( $edit_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) $row['title'] ) . '</a>';
			if ( '' !== (string) ( $row['brand'] ?? '' ) ) {
				echo '<br /><span class="description">' . esc_html( (string) $row['brand'] ) . '</span>';
			}
			echo '</td>';

			if ( ! $editable ) {
				echo '<td>' . esc_html( (string) ( $row['brand'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( self::reason_label( (string) ( $row['reason'] ?? '' ) ) ) . '</td>';
				echo '</tr>';
				continue;
			}

			$in  = is_array( $row['input'] ?? null ) ? $row['input'] : array();
			$pos = (string) ( $in['position'] ?? '' );

			echo '<td>';
			if ( 'kit' === ( $row['kind'] ?? '' ) ) {
				echo '<strong>' . esc_html__( 'Kit (F + R)', 'motored-core' ) . '</strong>';
			} else {
				echo '<select name="pos_override[' . esc_attr( (string) $pid ) . ']">';
				$pos_opts = array(
					''                   => '— ' . __( 'Choose', 'motored-core' ) . ' —',
					TireSpecs::POS_FRONT => __( 'Front', 'motored-core' ),
					TireSpecs::POS_REAR  => __( 'Rear', 'motored-core' ),
					TireSpecs::POS_BOTH  => __( 'Both axles', 'motored-core' ),
				);
				foreach ( $pos_opts as $pk => $pl ) {
					echo '<option value="' . esc_attr( $pk ) . '"' . selected( $pos, $pk, false ) . '>' . esc_html( $pl ) . '</option>';
				}
				echo '</select>';
			}
			echo '</td>';

			$is_kit = 'kit' === ( $row['kind'] ?? '' );
			echo '<td>';
			if ( $is_kit ) {
				echo '<strong>' . esc_html__( 'Front tire', 'motored-core' ) . '</strong>';
			}
			self::render_spec_fields( $pid, $in, '' );
			if ( $is_kit ) {
				echo '<strong>' . esc_html__( 'Rear tire', 'motored-core' ) . '</strong>';
				self::render_spec_fields( $pid, $in, 'rear_' );
			}
			self::render_choice_field( $pid, $in, 'usage', __( 'Riding style', 'motored-core' ), AttributeInstaller::fixed_term_sets()[ TireSpecs::ATTR_USAGE ] );
			echo '</td><td>';
			self::render_override_field( $pid, $in, 'line', __( 'Model (optional)', 'motored-core' ) );
			if ( $is_kit ) {
				self::render_override_field( $pid, $in, 'rear_line', __( 'Rear tire', 'motored-core' ) );
			}
			echo '</td>';
			echo '<td>' . esc_html( self::confidence_summary( $row ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody>';
		Ui::table_close();

		if ( $editable ) {
			echo '<p class="motored-actions">';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Apply selected products', 'motored-core' ) . '</button>';
			echo ' <span class="description">' . esc_html__( 'Only checked rows with a valid position are scheduled; existing filled sheets are never overwritten.', 'motored-core' ) . '</span>';
			echo '</p></form>';
		}

		if ( $total_pages > 1 ) {
			echo '<p class="motored-actions">';
			for ( $p = 1; $p <= $total_pages; $p++ ) {
				$p_url = add_query_arg(
					array(
						'filter' => $filter,
						'paged'  => $p,
					),
					$base_url
				);
				if ( $p === $paged ) {
					echo '<strong>' . esc_html( (string) $p ) . '</strong> ';
				} else {
					echo '<a class="button button-small" href="' . esc_url( $p_url ) . '">' . esc_html( (string) $p ) . '</a> ';
				}
			}
			echo '</p>';
		}
		Ui::box_close();
	}

	/**
	 * Renders the active or completed Action Scheduler job status box.
	 *
	 * @param string $filter Active filter view.
	 */
	private function render_job_box( string $filter ): void {
		$job = TireAutofillService::job_status();
		if ( null === $job ) {
			return;
		}
		$status    = (string) ( $job['status'] ?? '' );
		$total     = (int) ( $job['total'] ?? 0 );
		$processed = (int) ( $job['processed'] ?? 0 );
		$applied   = (int) ( $job['applied'] ?? 0 );
		$skipped   = (int) ( $job['skipped'] ?? 0 );
		$errors    = (int) ( $job['errors'] ?? 0 );

		Ui::box_open();
		echo '<div class="motored-box__head">';
		echo '<h2 class="motored-box__title">' . esc_html(
			'running' === $status
				? __( 'Auto-fill batch in progress', 'motored-core' )
				: __( 'Last auto-fill batch completed', 'motored-core' )
		) . '</h2>';
		echo '<div class="motored-actions">';
		if ( 'running' === $status ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
			echo '<input type="hidden" name="op" value="step_batch" />';
			echo '<input type="hidden" name="filter" value="' . esc_attr( $filter ) . '" />';
			wp_nonce_field( self::ACTION, self::NONCE );
			echo '<button type="submit" class="button">' . esc_html__( 'Run next batch now', 'motored-core' ) . '</button>';
			echo '</form>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="op" value="clear_job" />';
		echo '<input type="hidden" name="filter" value="' . esc_attr( $filter ) . '" />';
		wp_nonce_field( self::ACTION, self::NONCE );
		echo '<button type="submit" class="button">' . esc_html( 'running' === $status ? __( 'Cancel batch', 'motored-core' ) : __( 'Dismiss', 'motored-core' ) ) . '</button>';
		echo '</form>';
		echo '</div></div>';

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: processed count, 2: total count, 3: applied count, 4: skipped count, 5: error count. */
				__( 'Processed: %1$d / %2$d — Applied: %3$d, Skipped: %4$d, Errors: %5$d.', 'motored-core' ),
				$processed,
				$total,
				$applied,
				$skipped,
				$errors
			)
		) . '</p>';
		Ui::box_close();
	}

	/**
	 * Prints feedback notice after POST redirect.
	 *
	 * @param string $code Notice key.
	 * @param int    $n    Item count.
	 */
	private function render_action_notice( string $code, int $n ): void {
		if ( '' === $code ) {
			return;
		}
		$msg = '';
		if ( 'scheduled' === $code ) {
			/* translators: %d: number of products queued. */
			$msg = sprintf( __( 'Auto-fill batch scheduled for %d products (Action Scheduler will process 25 per batch).', 'motored-core' ), $n );
		} elseif ( 'applied' === $code ) {
			/* translators: %d: number of products applied. */
			$msg = sprintf( __( 'Auto-fill finished for %d products.', 'motored-core' ), $n );
		} elseif ( 'stepped' === $code ) {
			/* translators: %d: total applied count so far. */
			$msg = sprintf( __( 'Batch step executed. Applied so far: %d.', 'motored-core' ), $n );
		} elseif ( 'cleared' === $code ) {
			$msg = __( 'Auto-fill batch state cleared.', 'motored-core' );
		} elseif ( 'busy' === $code ) {
			$msg = __( 'An auto-fill batch is already running or being processed. Try again after it finishes.', 'motored-core' );
		}
		if ( '' !== $msg ) {
			$notice_class = 'busy' === $code ? 'notice-warning' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $notice_class ) . ' is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		}
	}

	/**
	 * Lists fields accepted from the editable preview.
	 *
	 * @param bool $is_kit Whether the row has a rear axle.
	 * @return list<string>
	 */
	private static function editable_keys( bool $is_kit ): array {
		$keys = array( 'size', 'load', 'speed', 'construction', 'tube', 'line', 'usage' );
		return $is_kit ? array_merge( $keys, array( 'rear_size', 'rear_load', 'rear_speed', 'rear_construction', 'rear_tube', 'rear_line' ) ) : $keys;
	}

	/**
	 * Rejects choices not offered by the preview.
	 *
	 * @param array<string,mixed> $input Submitted values.
	 * @param bool                $is_kit Whether the row has a rear axle.
	 */
	private static function valid_choices( array $input, bool $is_kit ): bool {
		$fixed = AttributeInstaller::fixed_term_sets();
		foreach ( $is_kit ? array( '', 'rear_' ) : array( '' ) as $prefix ) {
			foreach ( array(
				'construction' => TireSpecs::ATTR_CONSTRUCTION,
				'tube'         => TireSpecs::ATTR_TUBE,
			) as $key => $attribute ) {
				$value = (string) ( $input[ $prefix . $key ] ?? '' );
				if ( '' !== $value && ! isset( $fixed[ $attribute ][ $value ] ) ) {
					return false;
				}
			}
		}
		$usage = (string) ( $input['usage'] ?? '' );
		return '' === $usage || isset( $fixed[ TireSpecs::ATTR_USAGE ][ $usage ] );
	}

	/**
	 * Renders an axle's editable specifications.
	 *
	 * @param int                 $id Product ID.
	 * @param array<string,mixed> $input Parsed values.
	 * @param string              $prefix Axle key prefix.
	 */
	private static function render_spec_fields( int $id, array $input, string $prefix ): void {
		self::render_override_field( $id, $input, $prefix . 'size', __( 'Size (as printed on the tire)', 'motored-core' ) );
		self::render_override_field( $id, $input, $prefix . 'load', __( 'Load index', 'motored-core' ) );
		self::render_override_field( $id, $input, $prefix . 'speed', __( 'Speed rating', 'motored-core' ) );
		$fixed = AttributeInstaller::fixed_term_sets();
		self::render_choice_field( $id, $input, $prefix . 'construction', __( 'Construction', 'motored-core' ), $fixed[ TireSpecs::ATTR_CONSTRUCTION ] );
		self::render_choice_field( $id, $input, $prefix . 'tube', __( 'Tube type', 'motored-core' ), $fixed[ TireSpecs::ATTR_TUBE ] );
	}

	/**
	 * Renders an editable text field.
	 *
	 * @param int                 $id Product ID.
	 * @param array<string,mixed> $input Parsed values.
	 * @param string              $key Field key.
	 * @param string              $label Field label.
	 */
	private static function render_override_field( int $id, array $input, string $key, string $label ): void {
		$field_id = 'motored-af-' . $id . '-' . $key;
		$html     = '<input type="text" id="' . esc_attr( $field_id ) . '" name="spec_override[' . esc_attr( (string) $id ) . '][' . esc_attr( $key ) . ']" value="' . esc_attr( (string) ( $input[ $key ] ?? '' ) ) . '" />';
		Ui::field( $label, $field_id, $html );
	}

	/**
	 * Renders an editable fixed-choice field.
	 *
	 * @param int                      $id Product ID.
	 * @param array<string,mixed>      $input Parsed values.
	 * @param string                   $key Field key.
	 * @param string                   $label Field label.
	 * @param array<int|string,string> $choices Allowed values.
	 */
	private static function render_choice_field( int $id, array $input, string $key, string $label, array $choices ): void {
		$field_id = 'motored-af-' . $id . '-' . $key;
		$html     = '<select id="' . esc_attr( $field_id ) . '" name="spec_override[' . esc_attr( (string) $id ) . '][' . esc_attr( $key ) . ']"><option value="">—</option>';
		foreach ( $choices as $value => $name ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) ( $input[ $key ] ?? '' ), (string) $value, false ) . '>' . esc_html( $name ) . '</option>';
		}
		Ui::field( $label, $field_id, $html . '</select>' );
	}

	/**
	 * Human-readable confidence and kit-enrichment summary.
	 *
	 * @param array<string,mixed> $row Analyzed row.
	 */
	private static function confidence_summary( array $row ): string {
		$conf = (string) ( $row['confidence'] ?? '' );
		$lbl  = TireTitleParser::CONF_HIGH === $conf
			? __( 'High', 'motored-core' )
			: ( TireTitleParser::CONF_MEDIUM === $conf ? __( 'Medium', 'motored-core' ) : __( 'Low', 'motored-core' ) );

		if ( 'kit' === ( $row['kind'] ?? '' ) ) {
			$enr = (string) ( $row['kit_enrichment'] ?? 'none' );
			if ( 'matched' === $enr ) {
				return $lbl . ' — ' . sprintf(
					/* translators: 1: front unit product ID, 2: rear unit product ID. */
					__( 'Specs inherited from #%1$d + #%2$d', 'motored-core' ),
					(int) ( $row['source_front_id'] ?? 0 ),
					(int) ( $row['source_rear_id'] ?? 0 )
				);
			}
			if ( 'partial' === $enr ) {
				return $lbl . ' — ' . __( 'Partial unit match', 'motored-core' );
			}
			if ( 'conflict' === $enr ) {
				return $lbl . ' — ' . __( 'Multiple unit specs (sizes only)', 'motored-core' );
			}
			return $lbl . ' — ' . __( 'Sizes from title only', 'motored-core' );
		}

		$notes = is_array( $row['notes'] ?? null ) ? $row['notes'] : array();
		if ( in_array( 'fitment_ambiguous', $notes, true ) ) {
			return $lbl . ' — ' . __( 'Used on both axles (verify)', 'motored-core' );
		}
		if ( in_array( 'position_unknown', $notes, true ) ) {
			return $lbl . ' — ' . __( 'Choose position', 'motored-core' );
		}
		return $lbl;
	}

	/**
	 * Translates a skip/already_filled reason code.
	 *
	 * @param string $reason Reason key.
	 */
	private static function reason_label( string $reason ): string {
		if ( 'already_filled' === $reason ) {
			return __( 'Has existing tire attributes (untouched)', 'motored-core' );
		}
		if ( 'non_tire' === $reason ) {
			return __( 'Non-tire product (ignored)', 'motored-core' );
		}
		return __( 'No tire size found in title', 'motored-core' );
	}
}
