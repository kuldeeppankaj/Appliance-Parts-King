<?php

declare( strict_types=1 );

namespace SupplierHub;

use SupplierHub\Admin\SettingsPage;
use SupplierHub\Cart\CartFlagger;
use SupplierHub\Cart\CartLineRenderer;
use SupplierHub\Cart\CartModule;
use SupplierHub\Cart\UnifiedCartHandler;
use SupplierHub\Catalog\ProductAggregator;
use SupplierHub\Inventory\CheckoutInventoryValidator;
use SupplierHub\Inventory\InventoryAggregator;
use SupplierHub\Location\CheckoutLocationValidator;
use SupplierHub\Location\GeocodingService;
use SupplierHub\Location\LocationModule;
use SupplierHub\Location\LocationStore;
use SupplierHub\Location\PlacesService;
use SupplierHub\Location\WarehouseDiscovery;
use SupplierHub\Location\WarehouseLocator;
use SupplierHub\Orders\OrderModule;
use SupplierHub\Orders\OrderScoper;
use SupplierHub\Orders\OrderSplitter;
use SupplierHub\Orders\OrderStatusCollector;
use SupplierHub\Backorder\BackorderModule;
use SupplierHub\SearchIndex\SearchIndexModule;
use SupplierHub\Orders\OrderStatusManager;
use SupplierHub\Orders\OrderStatusCron;
use SupplierHub\Orders\SupplierApiCapture;
use SupplierHub\Cancel\OrderCancelModule;
use SupplierHub\Return_\ReturnStatuses;
use SupplierHub\Return_\ReturnRequest;
use SupplierHub\Return_\ReturnProcessor;
use SupplierHub\Return_\ReturnFrontend;
use SupplierHub\Return_\ReturnAdminUI;
use SupplierHub\Pricing\MarkupEngine;
use SupplierHub\Pricing\PricingEngine;
use SupplierHub\Presentation\BrandsModule;
use SupplierHub\Presentation\DataProvider;
use SupplierHub\Presentation\ModelPartsStatus;
use SupplierHub\Presentation\PresentationModule;
use SupplierHub\Presentation\Router;
use SupplierHub\Presentation\TemplateLoader;
use SupplierHub\Search\Deduplicator;
use SupplierHub\Search\UnifiedSearchService;
use SupplierHub\Support\Logger;
use SupplierHub\Support\Settings;
use SupplierHub\Spike\SpikeRunner;
use SupplierHub\Suppliers\EncompassAdapter;
use SupplierHub\Suppliers\MSupplyAdapter;
use SupplierHub\Suppliers\SupplierRegistry;
use SupplierHub\Zoho\ZohoClient;
use SupplierHub\Zoho\ZohoContactModule;
use SupplierHub\Zoho\ZohoProductModule;
use SupplierHub\Zoho\ZohoOrderModule;
use SupplierHub\Zoho\ZohoSettingsPage;

/**
 * Composition root & singleton entry point for Supplier Hub.
 *
 * Responsibilities in Phase 0:
 *  - build the service container,
 *  - register core services (settings, logger, registry, adapters),
 *  - expose the `supplier_hub_booted` action so extensions can decorate
 *    or override bindings once everything exists.
 *
 * Feature wiring (search UI, cart, checkout, orders, CRM) is added in the
 * later phases and registered from `register_features()`.
 */
final class Plugin {

	/** Fires after all core services are registered. */
	public const BOOTED_ACTION = 'supplier_hub_booted';

	private static ?Plugin $instance = null;

	private Container $container;

	private bool $booted = false;

	private function __construct() {
		$this->container = new Container();
	}

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function container(): Container {
		return $this->container;
	}

	/**
	 * Shortcut to resolve a service from the container.
	 *
	 * @param string $id Service id.
	 * @return mixed
	 */
	public function service( string $id ): mixed {
		return $this->container->get( $id );
	}

	/**
	 * Boot the plugin. Idempotent.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->register_core_services();
		$this->register_features();

		/**
		 * Fires once Supplier Hub core services are registered.
		 *
		 * @param Container $container The service container.
		 */
		do_action( self::BOOTED_ACTION, $this->container );
	}

	/**
	 * Register the always-on core services.
	 */
	private function register_core_services(): void {
		$c = $this->container;

		$c->set( Logger::class, static fn (): Logger => new Logger() );

		$c->set( Settings::class, static fn (): Settings => new Settings() );

		$c->set(
			MSupplyAdapter::class,
			static fn ( Container $c ): MSupplyAdapter => new MSupplyAdapter(
				$c->get( Logger::class )
			)
		);

		$c->set(
			EncompassAdapter::class,
			static fn ( Container $c ): EncompassAdapter => new EncompassAdapter(
				$c->get( Logger::class )
			)
		);

		$c->set(
			SupplierRegistry::class,
			static function ( Container $c ): SupplierRegistry {
				$registry = new SupplierRegistry( $c->get( Settings::class ) );
				$registry->add( $c->get( MSupplyAdapter::class ) );
				$registry->add( $c->get( EncompassAdapter::class ) );

				return $registry;
			}
		);

		$c->set(
			SpikeRunner::class,
			static fn ( Container $c ): SpikeRunner => new SpikeRunner(
				$c->get( SupplierRegistry::class )
			)
		);

		// --- Phase 1: Unified Search ---
		$c->set( Deduplicator::class, static fn (): Deduplicator => new Deduplicator() );

		$c->set(
			UnifiedSearchService::class,
			static fn ( Container $c ): UnifiedSearchService => new UnifiedSearchService(
				$c->get( SupplierRegistry::class ),
				$c->get( Deduplicator::class ),
				$c->get( Logger::class ),
				$c->get( Settings::class )
			)
		);

		// --- Phase 2: Unified Product & Inventory ---
		$c->set(
			InventoryAggregator::class,
			static fn ( Container $c ): InventoryAggregator => new InventoryAggregator(
				$c->get( SupplierRegistry::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			ProductAggregator::class,
			static fn ( Container $c ): ProductAggregator => new ProductAggregator(
				$c->get( SupplierRegistry::class ),
				$c->get( InventoryAggregator::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			CheckoutInventoryValidator::class,
			static fn ( Container $c ): CheckoutInventoryValidator => new CheckoutInventoryValidator(
				$c->get( InventoryAggregator::class ),
				$c->get( Settings::class )
			)
		);

		// --- Phase 3: Pricing Engine ---
		$c->set(
			MarkupEngine::class,
			static fn ( Container $c ): MarkupEngine => new MarkupEngine(
				$c->get( Settings::class )
			)
		);

		$c->set(
			PricingEngine::class,
			static fn ( Container $c ): PricingEngine => new PricingEngine(
				$c->get( SupplierRegistry::class ),
				$c->get( MarkupEngine::class ),
				$c->get( Logger::class )
			)
		);

		// --- Module 5: Location-based nearest-warehouse inventory (5A foundation) ---
		$c->set(
			GeocodingService::class,
			static fn ( Container $c ): GeocodingService => new GeocodingService(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			WarehouseLocator::class,
			static fn ( Container $c ): WarehouseLocator => new WarehouseLocator(
				$c->get( GeocodingService::class )
			)
		);

		$c->set(
			WarehouseDiscovery::class,
			static fn ( Container $c ): WarehouseDiscovery => new WarehouseDiscovery(
				$c->get( GeocodingService::class ),
				$c->get( Logger::class )
			)
		);

		$c->set( LocationStore::class, static fn (): LocationStore => new LocationStore() );

		$c->set(
			PlacesService::class,
			static fn ( Container $c ): PlacesService => new PlacesService(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			LocationModule::class,
			static fn ( Container $c ): LocationModule => new LocationModule(
				$c->get( LocationStore::class ),
				$c->get( GeocodingService::class ),
				$c->get( Settings::class ),
				$c->get( Logger::class ),
				$c->get( DataProvider::class ),
				$c->get( PlacesService::class )
			)
		);

		$c->set(
			CheckoutLocationValidator::class,
			static fn ( Container $c ): CheckoutLocationValidator => new CheckoutLocationValidator(
				$c->get( LocationStore::class ),
				$c->get( GeocodingService::class ),
				$c->get( WarehouseLocator::class ),
				$c->get( InventoryAggregator::class ),
				$c->get( PricingEngine::class ),
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		// --- Module 6: order submission coordination (Strategy A) ---
		$c->set( OrderScoper::class, static fn (): OrderScoper => new OrderScoper() );

		$c->set(
			OrderModule::class,
			static fn ( Container $c ): OrderModule => new OrderModule(
				$c->get( OrderScoper::class ),
				$c->get( LocationStore::class ),
				$c->get( GeocodingService::class ),
				$c->get( WarehouseLocator::class ),
				$c->get( InventoryAggregator::class ),
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		$c->set( SupplierApiCapture::class, static fn (): SupplierApiCapture => new SupplierApiCapture() );

		// Order Cancel module (Hub-owned, separate). mSupply cancel + status
		// orchestration; Encompass keeps its own Canceller.
		$c->set(
			OrderCancelModule::class,
			static fn ( Container $c ): OrderCancelModule => new OrderCancelModule(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		// Order Return module (Hub-owned) — replaces the woocommerce-return-manager
		// plugin. Admin-approval workflow; Encompass now, mSupply/mixed later.
		$c->set( ReturnStatuses::class, static fn (): ReturnStatuses => new ReturnStatuses() );
		$c->set( ReturnRequest::class, static fn (): ReturnRequest => new ReturnRequest() );
		$c->set(
			ReturnProcessor::class,
			static fn ( Container $c ): ReturnProcessor => new ReturnProcessor( $c->get( Logger::class ) )
		);
		$c->set( ReturnFrontend::class, static fn (): ReturnFrontend => new ReturnFrontend() );
		$c->set(
			ReturnAdminUI::class,
			static fn ( Container $c ): ReturnAdminUI => new ReturnAdminUI( $c->get( ReturnProcessor::class ) )
		);

		// Zoho CRM (Hub-owned). Shared config/client; contacts module for now.
		$c->set( ZohoClient::class, static fn (): ZohoClient => new ZohoClient() );
		$c->set( ZohoSettingsPage::class, static fn (): ZohoSettingsPage => new ZohoSettingsPage() );
		$c->set(
			ZohoContactModule::class,
			static fn ( Container $c ): ZohoContactModule => new ZohoContactModule(
				$c->get( Logger::class ),
				$c->get( ZohoClient::class )
			)
		);
		$c->set(
			ZohoProductModule::class,
			static fn ( Container $c ): ZohoProductModule => new ZohoProductModule(
				$c->get( Logger::class ),
				$c->get( ZohoClient::class )
			)
		);
		$c->set(
			ZohoOrderModule::class,
			static fn ( Container $c ): ZohoOrderModule => new ZohoOrderModule(
				$c->get( Logger::class ),
				$c->get( ZohoClient::class ),
				$c->get( ZohoProductModule::class ),
				$c->get( ZohoContactModule::class )
			)
		);

		$c->set( OrderStatusCollector::class, static fn (): OrderStatusCollector => new OrderStatusCollector() );
		$c->set( OrderStatusManager::class, static fn (): OrderStatusManager => new OrderStatusManager() );
		$c->set( BackorderModule::class, static fn (): BackorderModule => new BackorderModule() );
		$c->set( SearchIndexModule::class, static fn (): SearchIndexModule => new SearchIndexModule() );
		$c->set(
			OrderStatusCron::class,
			static fn ( Container $c ): OrderStatusCron => new OrderStatusCron(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);

		$c->set(
			SettingsPage::class,
			static fn ( Container $c ): SettingsPage => new SettingsPage(
				$c->get( Settings::class )
			)
		);

		// --- Theme Phase C: Presentation (routing + template loader) ---
		$c->set( TemplateLoader::class, static fn (): TemplateLoader => new TemplateLoader() );

		$c->set(
			DataProvider::class,
			static fn ( Container $c ): DataProvider => new DataProvider(
				$c->get( UnifiedSearchService::class ),
				$c->get( ProductAggregator::class ),
				$c->get( PricingEngine::class ),
				$c->get( SupplierRegistry::class ),
				$c->get( MarkupEngine::class ),
				$c->get( LocationStore::class ),
				$c->get( WarehouseLocator::class ),
				$c->get( Settings::class )
			)
		);

		$c->set(
			ModelPartsStatus::class,
			static fn ( Container $c ): ModelPartsStatus => new ModelPartsStatus(
				$c->get( SupplierRegistry::class ),
				$c->get( PricingEngine::class )
			)
		);

		$c->set(
			Router::class,
			static fn ( Container $c ): Router => new Router(
				$c->get( TemplateLoader::class ),
				$c->get( DataProvider::class )
			)
		);

		$c->set(
			PresentationModule::class,
			static fn ( Container $c ): PresentationModule => new PresentationModule(
				$c->get( Router::class )
			)
		);

		$c->set(
			BrandsModule::class,
			static fn ( Container $c ): BrandsModule => new BrandsModule(
				$c->get( SupplierRegistry::class ),
				$c->get( TemplateLoader::class )
			)
		);

		// --- Phase 4: Unified Cart & Checkout ---
		$c->set( CartFlagger::class, static fn (): CartFlagger => new CartFlagger() );
		$c->set( OrderSplitter::class, static fn (): OrderSplitter => new OrderSplitter() );
		$c->set( CartLineRenderer::class, static fn (): CartLineRenderer => new CartLineRenderer() );
		$c->set(
			UnifiedCartHandler::class,
			static fn ( Container $c ): UnifiedCartHandler => new UnifiedCartHandler(
				$c->get( Settings::class ),
				$c->get( Logger::class )
			)
		);
		$c->set(
			CartModule::class,
			static fn ( Container $c ): CartModule => new CartModule(
				$c->get( CartFlagger::class ),
				$c->get( UnifiedCartHandler::class ),
				$c->get( CartLineRenderer::class )
			)
		);
	}

	/**
	 * Register feature modules. Populated phase by phase.
	 */
	private function register_features(): void {
		// Theme Phase C: front-end routing + template rendering.
		$this->container->get( PresentationModule::class )->register();

		// Lazy price/stock AJAX for the model-details parts grid.
		$this->container->get( ModelPartsStatus::class )->register();

		// Brands listing shortcode ([supplier_hub_brands]).
		$this->container->get( BrandsModule::class )->register();

		// NOTE: mSupply native-WC PDP/shop/cart prices are marked up by the
		// dedicated "WooCommerce Product Markup Rules" plugin's own price filters.
		// We deliberately do NOT add a Hub price filter here — doing so double-
		// marked-up the native pages. The Hub only marks up its OWN rendering
		// (search cards / Encompass PDP) via the adapter + MarkupEngine, reading
		// the RAW _regular_price so it never stacks on the plugin's display markup.

		// Phase 4: unified cart flag + admin supplier column.
		$this->container->get( CartModule::class )->register();

		// Module 5: admin settings page (Google Geocoding key + enable toggle).
		if ( is_admin() ) {
			$this->container->get( SettingsPage::class )->register();
		}

		// Module 5B: customer location capture (AJAX + front-end script).
		// Self-gates internally: no-ops unless location inventory is enabled.
		$this->container->get( LocationModule::class )->register();

		// Module 5D: checkout enforcement by billing address.
		$this->container->get( CheckoutLocationValidator::class )->register();

		// Module 6: scope supplier submissions to their own lines + route mSupply
		// warehouse + capture API req/resp + consolidate per-supplier status.
		$this->container->get( OrderModule::class )->register();
		$this->container->get( SupplierApiCapture::class )->register();
		$this->container->get( OrderStatusCollector::class )->register();

		// Module 6.4: Hub owns the unified WC order status. Both supplier plugins
		// keep polling and set a status; this recomputes the combined status
		// (least-advanced supplier wins) so a mixed order is only "completed" once
		// BOTH suppliers are terminal. Registers the custom "Shipped" status too.
		$this->container->get( OrderStatusManager::class )->register();

		// Backorder module (isolated, default OFF): order out-of-stock parts for
		// mSupply / Encompass; status driven by each supplier's status API.
		$this->container->get( BackorderModule::class )->register();

		// mSupply search index (default OFF; WP-CLI build/compare available regardless).
		// With APK_PERF_MSUPPLY_INDEX unset and no index built it adds no web-request hooks.
		$this->container->get( SearchIndexModule::class )->register();

		

		// Module 6.5: recurring mSupply status poll. Encompass self-crons every
		// 10 min; mSupply has no cron (only refreshes on order-edit load), so we
		// poll open mSupply orders on a schedule and drive its refresh() — which
		// then feeds OrderStatusManager to recompute the unified status.
		$this->container->get( OrderStatusCron::class )->register();

		// Order Cancel module — mSupply cancel API + status confirm/revert.
		$this->container->get( OrderCancelModule::class )->register();

		// Order Return module — statuses, CPT, frontend; admin UI only in admin.
		$this->container->get( ReturnStatuses::class )->register();
		$this->container->get( ReturnRequest::class )->register();
		$this->container->get( ReturnFrontend::class )->register();
		if ( is_admin() ) {
			$this->container->get( ReturnAdminUI::class )->register();
		}

		// Zoho CRM sync (Hub-owned). Admin settings page + contact sync.
		if ( is_admin() ) {
			$this->container->get( ZohoSettingsPage::class )->register();
		}
		$this->container->get( ZohoContactModule::class )->register();
		$this->container->get( ZohoOrderModule::class )->register();
	}
}
