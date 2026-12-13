<?php

namespace MediaWiki\Extension\AbuseFilter;

use MediaWiki\Extension\AbuseFilter\Filter\Flags;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\SpecialPage\SpecialPage;

/**
 * @internal
 */
class FilterUtils {
	/**
	 * Given a bitmask of privacy levels, return if the hidden flag is set
	 *
	 * @param int $privacyLevel
	 * @return bool
	 */
	public static function isHidden( int $privacyLevel ) {
		return (bool)( Flags::FILTER_HIDDEN & $privacyLevel );
	}

	/**
	 * Given a bitmask, return if the protected flag is set
	 *
	 * @param int $privacyLevel
	 * @return bool
	 */
	public static function isProtected( int $privacyLevel ) {
		return (bool)( Flags::FILTER_USES_PROTECTED_VARS & $privacyLevel );
	}

	/**
	 * Given a bitmask of privacy levels, return if the filter is suppressed
	 *
	 * @param int $privacyLevel
	 * @return bool
	 */
	public static function isSuppressed( int $privacyLevel ): bool {
		return (bool)( Flags::FILTER_SUPPRESSED & $privacyLevel );
	}

	/**
	 * Get a link to the diff between the latest version of a filter and the one before it.
	 *
	 * @param LinkRenderer $linkRenderer
	 * @param int $id The filter ID
	 * @param string|null $text Plain text for the link. If null, the title of the target page is used.
	 * @return string HTML
	 */
	public static function getLinkToLatestDiff( LinkRenderer $linkRenderer, int $id, ?string $text = null ): string {
		return $linkRenderer->makeKnownLink(
			SpecialPage::getTitleFor( 'AbuseFilter', "history/$id/diff/prev/cur" ),
			$text
		);
	}
}
