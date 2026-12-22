<?php
/**
 * WP_RTC_Metrics class
 *
 * @package WPRealTimeCollaboration
 * @since 0.0.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_RTC_Metrics' ) ) {

	/**
	 * Counters, gauges and histograms kept in this process's memory, with
	 * their output in the Prometheus text format.
	 *
	 * The sync daemon is one long-lived process, so its numbers need no
	 * shared store: they start at zero when the process starts and a
	 * scrape reads them from the process itself.
	 *
	 * Recording never throws and never fails the caller: a name that was
	 * not registered is ignored. The caller keeps label values to a fixed
	 * set, because every new value is a new series.
	 *
	 * @since 0.0.3
	 * @access private
	 */
	final class WP_RTC_Metrics {
		/**
		 * The prefix of every metric name when a host sets none.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const DEFAULT_PREFIX = 'wp_rtc';

		/**
		 * The Content-Type of render()'s output.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

		/**
		 * The prefix of every metric name, without the joining underscore.
		 *
		 * @since 0.0.3
		 * @var string
		 */
		private string $prefix;

		/**
		 * Rendered `name="value"` pairs that every sample carries, before
		 * its own labels.
		 *
		 * @since 0.0.3
		 * @var string[]
		 */
		private array $constant_pairs = array();

		/**
		 * The names of the labels that every sample carries.
		 *
		 * @since 0.0.3
		 * @var string[]
		 */
		private array $constant_names = array();

		/**
		 * Registered metrics by name (without the prefix), in the order
		 * they were registered.
		 *
		 * Each entry:
		 * - type:    string 'counter', 'gauge' or 'histogram'.
		 * - help:    string One-line description.
		 * - labels:  string[] Label names, in output order.
		 * - buckets: float[] Upper bounds, ascending (histograms only).
		 * - series:  array<string, array> One entry per set of label
		 *            values: `labels` (the values) and either `value`, or
		 *            `counts` (per bucket, not cumulative), `sum` and
		 *            `count` for a histogram.
		 *
		 * @since 0.0.3
		 * @var array<string, array<string, mixed>>
		 */
		private array $metrics = array();

		/**
		 * Constructor.
		 *
		 * @since 0.0.3
		 *
		 * @param string                $prefix          Prefix of every metric
		 *                                               name. One that is not a
		 *                                               valid Prometheus name is
		 *                                               replaced with the default.
		 * @param array<string, string> $constant_labels Label values by label
		 *                                               name, added to every
		 *                                               sample of every metric.
		 *                                               A name that is not a
		 *                                               valid label name is
		 *                                               left out.
		 */
		public function __construct( string $prefix = self::DEFAULT_PREFIX, array $constant_labels = array() ) {
			$prefix = rtrim( $prefix, '_' );
			// The D modifier keeps `$` from matching before a final line break.
			$this->prefix = 1 === preg_match( '/^[a-zA-Z_:][a-zA-Z0-9_:]*$/D', $prefix ) ? $prefix : self::DEFAULT_PREFIX;

			foreach ( $constant_labels as $label => $value ) {
				$label = (string) $label;
				// `le` belongs to histograms, and `__` starts Prometheus's own names.
				if ( 1 !== preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $label ) || 'le' === $label || 0 === strpos( $label, '__' ) ) {
					continue;
				}
				$this->constant_names[] = $label;
				$this->constant_pairs[] = $label . '="' . self::escape_label_value( (string) $value ) . '"';
			}
		}

		/**
		 * Registers a number that only goes up.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $name   Name without the prefix.
		 * @param string   $help   One-line description.
		 * @param string[] $labels Label names.
		 */
		public function counter( string $name, string $help, array $labels = array() ): void {
			$this->register( 'counter', $name, $help, $labels );
		}

		/**
		 * Registers a number that goes up and down.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $name   Name without the prefix.
		 * @param string   $help   One-line description.
		 * @param string[] $labels Label names.
		 */
		public function gauge( string $name, string $help, array $labels = array() ): void {
			$this->register( 'gauge', $name, $help, $labels );
		}

		/**
		 * Registers a distribution of observed values.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $name    Name without the prefix.
		 * @param string   $help    One-line description.
		 * @param float[]  $buckets Upper bounds; +Inf is added in the output.
		 * @param string[] $labels  Label names.
		 */
		public function histogram( string $name, string $help, array $buckets, array $labels = array() ): void {
			$buckets = array_map( 'floatval', array_values( $buckets ) );
			sort( $buckets );
			$this->register( 'histogram', $name, $help, $labels, $buckets );
		}

		/**
		 * Adds to a counter or a gauge.
		 *
		 * @since 0.0.3
		 *
		 * @param string                $name   Name without the prefix.
		 * @param array<string, string> $labels Label values by label name.
		 * @param float                 $by     Amount to add. A counter
		 *                                      ignores a negative amount.
		 */
		public function inc( string $name, array $labels = array(), float $by = 1.0 ): void {
			if ( ! isset( $this->metrics[ $name ] ) || 'histogram' === $this->metrics[ $name ]['type'] ) {
				return;
			}
			if ( $by < 0 && 'counter' === $this->metrics[ $name ]['type'] ) {
				return;
			}

			$key = $this->series_key( $name, $labels );
			$this->metrics[ $name ]['series'][ $key ]['value'] += $by;
		}

		/**
		 * Sets a gauge. Also sets a counter, for a total the process
		 * already keeps elsewhere.
		 *
		 * @since 0.0.3
		 *
		 * @param string                $name   Name without the prefix.
		 * @param float                 $value  The new value.
		 * @param array<string, string> $labels Label values by label name.
		 */
		public function set( string $name, float $value, array $labels = array() ): void {
			if ( ! isset( $this->metrics[ $name ] ) || 'histogram' === $this->metrics[ $name ]['type'] ) {
				return;
			}

			$key = $this->series_key( $name, $labels );
			$this->metrics[ $name ]['series'][ $key ]['value'] = $value;
		}

		/**
		 * Records one value in a histogram.
		 *
		 * @since 0.0.3
		 *
		 * @param string                $name   Name without the prefix.
		 * @param float                 $value  The observed value.
		 * @param array<string, string> $labels Label values by label name.
		 */
		public function observe( string $name, float $value, array $labels = array() ): void {
			if ( ! isset( $this->metrics[ $name ] ) || 'histogram' !== $this->metrics[ $name ]['type'] ) {
				return;
			}

			$key     = $this->series_key( $name, $labels );
			$buckets = $this->metrics[ $name ]['buckets'];
			// The slot after the last bound holds values above every bound.
			$slot = count( $buckets );
			foreach ( $buckets as $index => $upper_bound ) {
				if ( $value <= $upper_bound ) {
					$slot = $index;
					break;
				}
			}

			++$this->metrics[ $name ]['series'][ $key ]['counts'][ $slot ];
			++$this->metrics[ $name ]['series'][ $key ]['count'];
			$this->metrics[ $name ]['series'][ $key ]['sum'] += $value;
		}

		/**
		 * Every metric in the Prometheus text format.
		 *
		 * @since 0.0.3
		 *
		 * @return string The scrape body.
		 */
		public function render(): string {
			$lines = array();

			foreach ( $this->metrics as $name => $metric ) {
				$full_name = $this->prefix . '_' . $name;
				$lines[]   = '# HELP ' . $full_name . ' ' . str_replace( array( '\\', "\n" ), array( '\\\\', '\\n' ), $metric['help'] );
				$lines[]   = '# TYPE ' . $full_name . ' ' . $metric['type'];

				foreach ( $metric['series'] as $series ) {
					$pairs = $this->constant_pairs;
					foreach ( $metric['labels'] as $index => $label ) {
						$pairs[] = $label . '="' . self::escape_label_value( $series['labels'][ $index ] ) . '"';
					}

					if ( 'histogram' !== $metric['type'] ) {
						$lines[] = $full_name . self::label_block( $pairs ) . ' ' . self::format_number( $series['value'] );
						continue;
					}

					$cumulative = 0;
					foreach ( $metric['buckets'] as $index => $upper_bound ) {
						$cumulative += $series['counts'][ $index ];
						$lines[]     = $full_name . '_bucket' . self::label_block( array_merge( $pairs, array( 'le="' . self::format_number( $upper_bound ) . '"' ) ) ) . ' ' . $cumulative;
					}
					$lines[] = $full_name . '_bucket' . self::label_block( array_merge( $pairs, array( 'le="+Inf"' ) ) ) . ' ' . $series['count'];
					$lines[] = $full_name . '_sum' . self::label_block( $pairs ) . ' ' . self::format_number( $series['sum'] );
					$lines[] = $full_name . '_count' . self::label_block( $pairs ) . ' ' . $series['count'];
				}
			}

			return implode( "\n", $lines ) . "\n";
		}

		/**
		 * Stores a metric's definition. A metric without labels has one
		 * series, which starts at zero so that it is in the first scrape.
		 * A label with the name of a constant label is left out, because a
		 * sample cannot carry one name twice.
		 *
		 * @since 0.0.3
		 *
		 * @param string   $type    'counter', 'gauge' or 'histogram'.
		 * @param string   $name    Name without the prefix.
		 * @param string   $help    One-line description.
		 * @param string[] $labels  Label names.
		 * @param float[]  $buckets Upper bounds, ascending (histograms only).
		 */
		private function register( string $type, string $name, string $help, array $labels, array $buckets = array() ): void {
			if ( isset( $this->metrics[ $name ] ) ) {
				return;
			}

			$labels = array_values( array_diff( $labels, $this->constant_names ) );

			$this->metrics[ $name ] = array(
				'buckets' => $buckets,
				'help'    => $help,
				'labels'  => $labels,
				'series'  => array(),
				'type'    => $type,
			);

			if ( array() === $labels ) {
				$this->series_key( $name, array() );
			}
		}

		/**
		 * The key of the series for a set of label values, creating the
		 * series at zero when it is new.
		 *
		 * @since 0.0.3
		 *
		 * @param string                $name   Registered metric name.
		 * @param array<string, string> $labels Label values by label name;
		 *                                      a missing one is ''.
		 * @return string The series key.
		 */
		private function series_key( string $name, array $labels ): string {
			$values = array();
			foreach ( $this->metrics[ $name ]['labels'] as $label ) {
				$values[] = (string) ( $labels[ $label ] ?? '' );
			}
			$key = implode( "\x1f", $values );

			if ( ! isset( $this->metrics[ $name ]['series'][ $key ] ) ) {
				$this->metrics[ $name ]['series'][ $key ] = 'histogram' === $this->metrics[ $name ]['type']
					? array(
						'count'  => 0,
						'counts' => array_fill( 0, count( $this->metrics[ $name ]['buckets'] ) + 1, 0 ),
						'labels' => $values,
						'sum'    => 0.0,
					)
					: array(
						'labels' => $values,
						'value'  => 0.0,
					);
			}

			return $key;
		}

		/**
		 * Joins label pairs into the `{a="b",c="d"}` part of a sample line.
		 *
		 * @since 0.0.3
		 *
		 * @param string[] $pairs Rendered `name="value"` pairs.
		 * @return string The label block, or '' without labels.
		 */
		private static function label_block( array $pairs ): string {
			return array() === $pairs ? '' : '{' . implode( ',', $pairs ) . '}';
		}

		/**
		 * Escapes a label value for the text format.
		 *
		 * @since 0.0.3
		 *
		 * @param string $value Raw label value.
		 * @return string Escaped value.
		 */
		private static function escape_label_value( string $value ): string {
			return str_replace( array( '\\', '"', "\n" ), array( '\\\\', '\\"', '\\n' ), $value );
		}

		/**
		 * Writes a number the way Prometheus reads it, whatever the
		 * locale: a whole number without a fraction, anything else with
		 * up to nine decimals.
		 *
		 * @since 0.0.3
		 *
		 * @param float $value The number.
		 * @return string The number as text.
		 */
		private static function format_number( float $value ): string {
			if ( floor( $value ) === $value && abs( $value ) < 1e15 ) {
				return sprintf( '%d', $value );
			}

			return rtrim( rtrim( sprintf( '%.9F', $value ), '0' ), '.' );
		}
	}
}
