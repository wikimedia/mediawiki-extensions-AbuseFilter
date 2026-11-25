<?php

namespace MediaWiki\Extension\AbuseFilter\Variables;

use MediaWiki\Extension\AbuseFilter\Parser\AFPData;

/**
 * Mutable value object that holds a list of variables
 */
class VariableHolder {
	/**
	 * @var (AFPData|LazyLoadedVariable)[]
	 */
	private array $mVars = [];

	/**
	 * @var LazyLoadedVariable[] Map of variable name to the placeholder that it was computed from,
	 *   for the lazy loaded variables which have been computed
	 */
	private array $computedLazyVars = [];

	/**
	 * Utility function to translate an array with shape [ varname => value ] into a self instance
	 *
	 * @param array $vars
	 * @return self
	 */
	public static function newFromArray( array $vars ): self {
		$ret = new self();
		foreach ( $vars as $var => $value ) {
			$ret->setVar( $var, $value );
		}
		return $ret;
	}

	/**
	 * @param string $variable
	 * @param mixed $datum
	 */
	public function setVar( string $variable, $datum ): void {
		$variable = strtolower( $variable );
		if ( !( $datum instanceof AFPData || $datum instanceof LazyLoadedVariable ) ) {
			$datum = AFPData::newFromPHPVar( $datum );
		}

		if ( $datum instanceof LazyLoadedVariable ) {
			unset( $this->computedLazyVars[$variable] );
		}
		$this->mVars[$variable] = $datum;
	}

	/**
	 * Replace a lazy loaded variable with its computed value, remembering that it was lazy loaded.
	 *
	 * @internal Use {@link VariablesManager::getVar} to compute a lazy loaded variable
	 * @param string $variable
	 * @param LazyLoadedVariable $placeholder The lazy loaded variable which was computed
	 * @param AFPData $value
	 */
	public function setComputedLazyVar( string $variable, LazyLoadedVariable $placeholder, AFPData $value ): void {
		$variable = strtolower( $variable );
		$this->mVars[$variable] = $value;
		$this->computedLazyVars[$variable] = $placeholder;
	}

	/**
	 * Get the lazy loaded variables which have been computed, at any stage.
	 *
	 * @return LazyLoadedVariable[] Map of variable name to the placeholder it was computed from
	 */
	public function getComputedLazyVars(): array {
		return $this->computedLazyVars;
	}

	/**
	 * Get all variables stored in this object
	 *
	 * @return (AFPData|LazyLoadedVariable)[]
	 */
	public function getVars(): array {
		return $this->mVars;
	}

	/**
	 * @param string $variable
	 * @param string $method
	 * @param array $parameters
	 * @param bool $requestDependent Whether the value can differ between requests for the same action. If true,
	 *   {@link EditStashCache} only reuses the filter results from the stashed edit when the computed value
	 *   is unchanged
	 */
	public function setLazyLoadVar(
		string $variable,
		string $method,
		array $parameters,
		bool $requestDependent = false
	): void {
		$placeholder = new LazyLoadedVariable( $method, $parameters, $requestDependent );
		$this->setVar( $variable, $placeholder );
	}

	/**
	 * Get a variable from the current object, or throw if not set
	 *
	 * @param string $varName The variable name
	 * @return AFPData|LazyLoadedVariable
	 */
	public function getVarThrow( string $varName ) {
		$varName = strtolower( $varName );
		if ( !$this->varIsSet( $varName ) ) {
			throw new UnsetVariableException( $varName );
		}
		return $this->mVars[$varName];
	}

	/**
	 * A stronger version of self::getVarThrow that also asserts that the variable was computed
	 * @param string $varName
	 * @return AFPData
	 * @codeCoverageIgnore
	 */
	public function getComputedVariable( string $varName ): AFPData {
		return $this->getVarThrow( $varName );
	}

	/**
	 * Merge any number of holders given as arguments into this holder.
	 */
	public function addHolders( self ...$holders ): void {
		foreach ( $holders as $addHolder ) {
			$this->mVars = array_merge( $this->mVars, $addHolder->mVars );
			$this->computedLazyVars = array_merge( $this->computedLazyVars, $addHolder->computedLazyVars );
		}
	}

	public function varIsSet( string $var ): bool {
		return array_key_exists( $var, $this->mVars );
	}

	public function removeVar( string $varName ): void {
		unset( $this->mVars[$varName] );
		unset( $this->computedLazyVars[$varName] );
	}
}
