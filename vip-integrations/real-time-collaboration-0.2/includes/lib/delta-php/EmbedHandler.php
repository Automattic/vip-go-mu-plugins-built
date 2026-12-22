<?php
/**
 * EmbedHandler interface.
 *
 * @package Automattic\Delta
 */

namespace Automattic\Delta;

/**
 * Port of the `EmbedHandler<T>` interface in Delta.ts.
 *
 * A handler tells Delta how to combine changes to one kind of embed.
 * Register it with Delta::registerEmbed().
 *
 * The values passed in use the internal data shape: a JSON object is a
 * stdClass, a JSON array is a PHP list. The returned value may use PHP
 * arrays. See the README for how PHP arrays are read.
 */
interface EmbedHandler {

	/**
	 * Composes two embed values.
	 *
	 * @param mixed $a        The first value.
	 * @param mixed $b        The value applied on top.
	 * @param bool  $keepNull True when both values are changes, not content.
	 * @return mixed The composed value.
	 */
	public function compose( $a, $b, bool $keepNull );

	/**
	 * Inverts an embed change against the base value.
	 *
	 * @param mixed $a The change.
	 * @param mixed $b The base value the change was applied to.
	 * @return mixed The change that undoes $a.
	 */
	public function invert( $a, $b );

	/**
	 * Transforms embed change $b against embed change $a.
	 *
	 * @param mixed $a        The change that happened first.
	 * @param mixed $b        The change to transform.
	 * @param bool  $priority True when $a wins a tie.
	 * @return mixed The transformed $b.
	 */
	public function transform( $a, $b, bool $priority );
}
