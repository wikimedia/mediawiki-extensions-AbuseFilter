<?php

namespace MediaWiki\Extension\AbuseFilter\Variables;

class LazyLoadedVariable {

	public function __construct(
		private readonly string $method,
		private readonly array $parameters,
		private readonly bool $requestDependent = false
	) {
	}

	public function getMethod(): string {
		return $this->method;
	}

	public function getParameters(): array {
		return $this->parameters;
	}

	/**
	 * Whether the value of this variable depends on the request that performs the action, and
	 * so may differ between requests for the same action.
	 *
	 * @see VariableHolder::setLazyLoadVar
	 */
	public function isRequestDependent(): bool {
		return $this->requestDependent;
	}
}
