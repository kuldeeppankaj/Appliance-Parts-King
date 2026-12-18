<?php

declare( strict_types=1 );

namespace SupplierHub\Presentation;

/**
 * Wires the presentation layer (Theme Phase C): template loader, data provider,
 * and router. Registered from Plugin::register_features().
 *
 * Self-contained: given its three collaborators, calling register() installs
 * the query vars, rewrites, template_redirect dispatch, and search shortcode.
 */
final class PresentationModule {

	public function __construct(
		private readonly Router $router,
	) {}

	public function register(): void {
		$this->router->register();
	}
}
