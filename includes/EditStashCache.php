<?php

namespace MediaWiki\Extension\AbuseFilter;

use InvalidArgumentException;
use MediaWiki\Extension\AbuseFilter\Parser\AFPData;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\Extension\AbuseFilter\Variables\VariablesManager;
use MediaWiki\Linker\LinkTarget;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\Stats\StatsFactory;

/**
 * Wrapper around cache for storing and retrieving data from edit stash
 */
class EditStashCache {

	private const string CACHE_VERSION = 'v6';

	public function __construct(
		private readonly BagOStuff $cache,
		private readonly StatsFactory $statsFactory,
		private readonly VariablesManager $variablesManager,
		private readonly LoggerInterface $logger,
		private readonly LinkTarget $target,
		private readonly string $group
	) {
	}

	/**
	 * @param VariableHolder $vars For creating the key, as they were before running the filters
	 * @param array $data Data to store
	 * @param VariableHolder|null $evaluatedVars The variables after running the filters. Used to
	 *   find the request dependent lazy-loaded variables which were computed while running the filters, so
	 *   that ::seek can check that their value is the same.
	 */
	public function store( VariableHolder $vars, array $data, ?VariableHolder $evaluatedVars = null ): void {
		$computedLazyVars = [];
		foreach ( $evaluatedVars?->getComputedLazyVars() ?? [] as $varName => $placeholder ) {
			$value = $evaluatedVars->getVarThrow( $varName );
			if ( $placeholder->isRequestDependent() && $value instanceof AFPData ) {
				$computedLazyVars[$varName] = $value->toNative();
			}
		}

		$key = $this->getStashKey( $vars );
		$this->cache->set( $key, [ 'data' => $data, 'computedLazyVars' => $computedLazyVars ], BagOStuff::TTL_MINUTE );
		$this->logCache( 'store', $key );
	}

	/**
	 * Search the cache to find data for a previous execution done for the current edit.
	 *
	 * @param VariableHolder $vars For creating the key
	 * @return false|array False on cache miss, the array with data otherwise
	 */
	public function seek( VariableHolder $vars ) {
		$key = $this->getStashKey( $vars );
		$value = $this->cache->get( $key );
		if ( $value !== false && !$this->areComputedLazyVarsUnchanged( $vars, $value['computedLazyVars'] ) ) {
			$value = false;
		}
		$status = $value !== false ? 'hit' : 'miss';
		$this->logCache( $status, $key );
		return $value !== false ? $value['data'] : false;
	}

	/**
	 * Checks that the request dependent lazy-loaded variables which were computed during the action
	 * that called {@link self::store} have the same value now.
	 *
	 * @param VariableHolder $vars
	 * @param array<string,mixed> $computedLazyVars Map of variable name to the value computed for the stashed edit
	 * @return bool
	 */
	private function areComputedLazyVarsUnchanged( VariableHolder $vars, array $computedLazyVars ): bool {
		foreach ( $computedLazyVars as $varName => $stashedValue ) {
			if (
				!$vars->varIsSet( $varName ) ||
				$this->variablesManager->getVar( $vars, $varName )->toNative() !== $stashedValue
			) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Log cache operations related to stashed edits, i.e. store, hit and miss
	 *
	 * @param string $type Either 'store', 'hit' or 'miss'
	 * @param string $key The cache key used
	 * @throws InvalidArgumentException
	 */
	private function logCache( string $type, string $key ): void {
		if ( !in_array( $type, [ 'store', 'hit', 'miss' ] ) ) {
			// @codeCoverageIgnoreStart
			throw new InvalidArgumentException( '$type must be either "store", "hit" or "miss"' );
			// @codeCoverageIgnoreEnd
		}
		$this->logger->debug(
			__METHOD__ . ": cache {logtype} for '{target}' (key {key}).",
			[ 'logtype' => $type, 'target' => $this->target, 'key' => $key ]
		);
		$this->statsFactory->withComponent( 'AbuseFilter' )
			->getCounter( 'check_stash_total' )
			->setLabel( 'result', $type )
			->increment();
	}

	/**
	 * Get the stash key for the current variables
	 *
	 * @param VariableHolder $vars
	 * @return string
	 */
	private function getStashKey( VariableHolder $vars ): string {
		$inputVars = $this->variablesManager->exportNonLazyVars( $vars );
		// Exclude noisy fields that have superficial changes
		$excludedVars = [
			'old_html' => true,
			'new_html' => true,
			'user_age' => true,
			'timestamp' => true,
			'page_age' => true,
			'page_last_edit_age' => true,
		];

		$inputVars = array_diff_key( $inputVars, $excludedVars );
		ksort( $inputVars );
		$hash = md5( serialize( $inputVars ) );

		return $this->cache->makeKey(
			'abusefilter-checkstash',
			$this->group,
			$hash,
			self::CACHE_VERSION
		);
	}

}
