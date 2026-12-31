<?php
/**
 * Purge MediaWiki MessageCache entries from Memcached (main cache + status +
 * WAN validation hash + WAN check keys), warm and verify the content-language
 * MessageCache, and then purge ResourceLoader MessageBlobStore.
 *
 * Usage:
 *   php maintenance/run.php ./scripts/purgeMessageCache.php
 *   php maintenance/run.php ./scripts/purgeMessageCache.php --dry-run
 *   php maintenance/run.php ./scripts/purgeMessageCache.php --lang=zh-cn,zh,en
 *
 * @file
 * @ingroup Maintenance
 */

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Language\LanguageCode;
use MediaWiki\Language\LanguageNameUtils;
use MediaWiki\Language\LocalisationCache;
use MediaWiki\Language\MessageCache;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\ObjectCache\EmptyBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;

// @codeCoverageIgnoreStart
require_once __DIR__ . '/../maintenance/Maintenance.php';
// @codeCoverageIgnoreEnd

class PurgeMessageCache extends Maintenance {

	/** Administrative keys stored inside the MessageCache blob array. */
	private const ADMIN_KEYS = [
		'VERSION' => true,
		'HASH' => true,
		'EXPIRY' => true,
		'LATEST' => true,
		'EXCESSIVE' => true,
	];

	public function __construct() {
		parent::__construct();
		$this->addDescription(
			'Delete MessageCache blobs and validation hashes from Memcached, touch WAN check keys '
			. '(to invalidate pod-local APCu caches), warm and verify the content-language cache, '
			. 'and purge ResourceLoader MessageBlobStore.'
		);
		$this->addOption(
			'lang',
			'Comma-separated defined language codes to purge (default: content language, its fallback '
				. 'chain, and all language subpages found in NS_MEDIAWIKI, plus WAN check keys for all '
				. 'defined languages)',
			false,
			true
		);
		$this->addOption(
			'dry-run',
			'Show target languages and keys without deleting, touching, or writing any cache entries'
		);
		$this->addOption(
			'no-warm',
			'Skip warming and verifying the content-language MessageCache after purging'
		);
		$this->addOption(
			'skip-blob-store',
			'Skip purging ResourceLoader MessageBlobStore'
		);
		$this->addOption(
			'force',
			'Allow proceeding when LocalisationCache is cold/expired (using auto-recache) or '
				. 'returns 0 messages for content language'
		);
	}

	public function execute() {
		$services = $this->getServiceContainer();
		$config = $this->getConfig();
		$contLang = $services->getContentLanguage();
		$contLangCode = $contLang->getCode();
		$langNameUtils = $services->getLanguageNameUtils();
		$langFallback = $services->getLanguageFallback();
		$messageCache = $services->getMessageCache();
		$wanCache = $services->getWANObjectCache();
		$mainCache = $services->getObjectCacheFactory()
			->getInstance( $config->get( MainConfigNames::MessageCacheType ) );

		$dryRun = $this->hasOption( 'dry-run' );
		$noWarm = $this->hasOption( 'no-warm' );
		$skipBlobStore = $this->hasOption( 'skip-blob-store' );
		$force = $this->hasOption( 'force' );
		$explicitLangOpt = $this->getOption( 'lang' );

		$definedLangs = $langNameUtils->getLanguageNames(
			LanguageNameUtils::AUTONYMS,
			LanguageNameUtils::DEFINED
		);

		// 1. Validate --lang before touching any cache (prevents `--lang --dry-run`
		// from swallowing `--dry-run`, rejects unknown codes, and canonicalizes BCP-47/aliases).
		if ( $explicitLangOpt !== null ) {
			$targetLangs = $this->parseExplicitLanguages(
				$explicitLangOpt,
				$contLangCode,
				$definedLangs,
				$langNameUtils
			);
		} else {
			$targetLangs = $this->discoverActiveLanguages(
				$contLangCode,
				$langFallback,
				$definedLangs
			);
		}

		$wikiId = WikiMap::getCurrentWikiId();

		// 2. Build a strictly non-writing LocalisationCache inspector (manualRecache=true,
		// clearStoreCallbacks=[]) so neither --dry-run nor --skip-blob-store can trigger
		// on-demand recaching or unexpected MessageBlobStore invalidations.
		$lcConf = $config->get( MainConfigNames::LocalisationCacheConf );
		$lcClass = $lcConf['class'] ?? LocalisationCache::class;
		$lcStore = LocalisationCache::getStoreFromConf(
			$lcConf,
			$config->get( MainConfigNames::CacheDirectory )
		);
		/** @var LocalisationCache $readOnlyLc */
		$readOnlyLc = new $lcClass(
			new ServiceOptions(
				LocalisationCache::CONSTRUCTOR_OPTIONS,
				[
					'forceRecache' => false,
					'manualRecache' => true,
				],
				$lcConf,
				$config
			),
			$lcStore,
			LoggerFactory::getInstance( 'localisation' ),
			[],
			$langNameUtils,
			$services->getHookContainer()
		);

		$checkCodes = array_values( array_unique( [
			$contLangCode,
			...$langFallback->getAll( $contLangCode ),
		] ) );
		$coldLangs = [];
		foreach ( $checkCodes as $c ) {
			if ( $readOnlyLc->isExpired( $c ) ) {
				$coldLangs[] = $c;
			}
		}

		$activeLc = $readOnlyLc;
		$lcCount = null;
		if ( !$coldLangs ) {
			$lcList = $readOnlyLc->getSubitemList( $contLangCode, 'messages' );
			$lcCount = is_array( $lcList ) ? count( $lcList ) : 0;
		} elseif ( !$dryRun && $force ) {
			// Caller explicitly requested --force on a cold cache: construct an auto-recaching
			// LocalisationCache with empty clearStoreCallbacks so --skip-blob-store is respected
			// and MessageBlobStore is only invalidated after MessageCache verification succeeds.
			/** @var LocalisationCache $activeLc */
			$activeLc = new $lcClass(
				new ServiceOptions(
					LocalisationCache::CONSTRUCTOR_OPTIONS,
					[
						'forceRecache' => false,
						'manualRecache' => false,
					],
					$lcConf,
					$config
				),
				$lcStore,
				LoggerFactory::getInstance( 'localisation' ),
				[],
				$langNameUtils,
				$services->getHookContainer()
			);
			$lcList = $activeLc->getSubitemList( $contLangCode, 'messages' );
			$lcCount = is_array( $lcList ) ? count( $lcList ) : 0;
		}

		$lcSummary = $lcCount !== null
			? (string)$lcCount
			: 'cold/expired (' . implode( ', ', $coldLangs ) . ')';

		$this->output(
			sprintf(
				"Wiki: %s | ContentLang: %s | MainCache: %s | l10n messages(%s): %s\n",
				$wikiId,
				$contLangCode,
				get_class( $mainCache ),
				$contLangCode,
				$lcSummary
			)
		);

		if ( !$dryRun && $coldLangs && !$force ) {
			$this->fatalError(
				"LocalisationCache is cold/expired for: " . implode( ', ', $coldLangs ) . ".\n"
				. "Run maintenance/run.php rebuildLocalisationCache first so this script never writes "
				. "l10n files or triggers implicit MessageBlobStore purges, or re-run with --force."
			);
		}

		if ( $lcCount === 0 && !$force ) {
			$this->fatalError(
				"LocalisationCache::getSubitemList('$contLangCode', 'messages') returned 0 messages.\n"
				. "Refusing to purge/rebuild an empty MessageCache (T438192). Deploy the LocalisationCache "
				. "fix first, or re-run with --force."
			);
		}

		$this->output(
			sprintf(
				"Target languages (%d): %s\n",
				count( $targetLangs ),
				implode( ', ', $targetLangs )
			)
		);

		// Compute any remaining defined languages whose WAN check keys should be touched
		// in default (non-`--lang`) mode, mirroring maintenance/rebuildmessages.php.
		$extraCheckLangs = [];
		if ( $explicitLangOpt === null ) {
			$targetSet = array_fill_keys( $targetLangs, true );
			foreach ( $definedLangs as $code => $_ ) {
				if ( !isset( $targetSet[$code] ) ) {
					$extraCheckLangs[] = $code;
				}
			}
		}

		$willWarm = !$noWarm && in_array( $contLangCode, $targetLangs, true );

		if ( $dryRun ) {
			foreach ( $targetLangs as $code ) {
				$blobKey = $mainCache->makeKey( 'messages', $code );
				$statusKey = $mainCache->makeKey( 'messages', $code, 'status' );
				$hashKey = $wanCache->makeKey( 'messages', $code, 'hash', 'v1' );
				$checkKey = $messageCache->getCheckKey( $code );
				$this->output(
					"  [dry-run] delete main:$blobKey, main:$statusKey, wan:$hashKey (no holdoff); "
					. "touch check:$checkKey (no holdoff)\n"
				);
			}
			if ( $extraCheckLangs ) {
				$this->output(
					sprintf(
						"  [dry-run] touch WAN check keys (no holdoff) for %d other defined languages\n",
						count( $extraCheckLangs )
					)
				);
			}
			if ( $willWarm ) {
				$this->output( "  [dry-run] warm and verify MessageCache($contLangCode) in shared cache\n" );
			}
			if ( !$skipBlobStore ) {
				$this->output( "  [dry-run] MessageBlobStore::clearGlobalCacheEntry() (after warm)\n" );
			}
			$this->output( "Dry run complete; no cache entries were modified.\n" );
			return;
		}

		// 3. Delete Memcached blobs/statuses/WAN hashes and touch WAN check keys without holdoff
		// so that immediate warming writes a live, non-volatile validation hash and running FPM
		// pods immediately discard any stale APCu copy.
		$mainWatch = $mainCache->watchErrors();
		$wanWatch = $wanCache->watchErrors();

		foreach ( $targetLangs as $code ) {
			$blobKey = $mainCache->makeKey( 'messages', $code );
			$statusKey = $mainCache->makeKey( 'messages', $code, 'status' );
			$hashKey = $wanCache->makeKey( 'messages', $code, 'hash', 'v1' );
			$checkKey = $messageCache->getCheckKey( $code );

			$okBlob = $mainCache->delete( $blobKey );
			$okStatus = $mainCache->delete( $statusKey );
			$okHash = $wanCache->delete( $hashKey, WANObjectCache::HOLDOFF_TTL_NONE );
			$okCheck = $wanCache->touchCheckKey( $checkKey, WANObjectCache::HOLDOFF_TTL_NONE );

			if ( !$okBlob || !$okStatus || !$okHash || !$okCheck ) {
				$this->fatalError(
					sprintf(
						"Cache purge failed for language '%s' (blob=%s, status=%s, hash=%s, check=%s).\n",
						$code,
						$okBlob ? 'ok' : 'FAIL',
						$okStatus ? 'ok' : 'FAIL',
						$okHash ? 'ok' : 'FAIL',
						$okCheck ? 'ok' : 'FAIL'
					)
				);
			}
		}

		foreach ( $extraCheckLangs as $code ) {
			$okCheck = $wanCache->touchCheckKey(
				$messageCache->getCheckKey( $code ),
				WANObjectCache::HOLDOFF_TTL_NONE
			);
			if ( !$okCheck ) {
				$this->fatalError( "Failed to touch WAN check key for language '$code'.\n" );
			}
		}

		$this->assertNoCacheError( $mainCache, $mainWatch, 'MainCache purge' );
		$this->assertNoCacheError( $wanCache, $wanWatch, 'WANObjectCache purge' );
		$wanCache->clearProcessCache();

		$this->output(
			sprintf(
				"Deleted Memcached blobs/hashes for %d language(s) and touched WAN check keys for %d language(s).\n",
				count( $targetLangs ),
				count( $targetLangs ) + count( $extraCheckLangs )
			)
		);

		// 4. Warm and verify content-language MessageCache using a fresh instance with
		// EmptyBagOStuff as srvCache and our non-writing $activeLc so prior in-process
		// state, CLI APCu, or implicit recaching cannot mask failures or trigger side effects.
		if ( $willWarm ) {
			// Ensure the warmed validation hash timestamp is strictly greater than the
			// HOLDOFF_TTL_NONE check-key timestamp even on very fast databases.
			usleep( 1000 );

			$freshMessageCache = new MessageCache(
				$wanCache,
				$mainCache,
				new EmptyBagOStuff(),
				$contLang,
				$services->getLanguageConverterFactory(),
				LoggerFactory::getInstance( 'MessageCache' ),
				new ServiceOptions( MessageCache::CONSTRUCTOR_OPTIONS, $config ),
				$activeLc,
				$langNameUtils,
				$langFallback,
				$services->getHookContainer(),
				$services->getMessageParser()
			);

			$warmMainWatch = $mainCache->watchErrors();
			$warmWanWatch = $wanCache->watchErrors();

			$loadedKeys = $freshMessageCache->getAllMessageKeys( $contLangCode );
			if ( !is_array( $loadedKeys ) ) {
				$this->fatalError( "Failed to reload MessageCache for '$contLangCode' after purge.\n" );
			}

			$this->assertNoCacheError( $mainCache, $warmMainWatch, 'MainCache warm' );
			$this->assertNoCacheError( $wanCache, $warmWanWatch, 'WANObjectCache warm' );

			$blobKey = $mainCache->makeKey( 'messages', $contLangCode );
			$statusKey = $mainCache->makeKey( 'messages', $contLangCode, 'status' );
			$hashKey = $wanCache->makeKey( 'messages', $contLangCode, 'hash', 'v1' );
			$checkKey = $freshMessageCache->getCheckKey( $contLangCode );

			$status = $mainCache->get( $statusKey );
			$blob = $mainCache->get( $blobKey );
			$wanCache->clearProcessCache();
			$curTTL = null;
			$hashVal = $wanCache->get( $hashKey, $curTTL, [ $checkKey ] );

			// Check for I/O errors during verification reads (a failed status read returns
			// false, which is otherwise indistinguishable from an absent status key).
			$this->assertNoCacheError( $mainCache, $warmMainWatch, 'MainCache verification' );
			$this->assertNoCacheError( $wanCache, $warmWanWatch, 'WANObjectCache verification' );

			if ( $status === 'error' ) {
				$this->fatalError(
					"MessageCache save failed for '$contLangCode': status key is 'error' (globally disabled for 5m).\n"
				);
			}

			if ( !is_array( $blob ) || !isset( $blob['VERSION'], $blob['HASH'], $blob['EXPIRY'] )
				|| !is_string( $blob['HASH'] ) || $blob['HASH'] === ''
			) {
				$this->fatalError(
					"Verification failed: shared MainCache blob '$blobKey' is missing or malformed after warm.\n"
				);
			}

			if ( !is_array( $hashVal ) || ( $hashVal['hash'] ?? null ) !== $blob['HASH'] ) {
				$this->fatalError(
					sprintf(
						"Verification failed: WAN validation hash '%s' does not match blob hash '%s' (got %s).\n",
						$hashKey,
						$blob['HASH'],
						is_array( $hashVal ) ? (string)( $hashVal['hash'] ?? 'null' ) : gettype( $hashVal )
					)
				);
			}
			if ( $curTTL === null || $curTTL <= 0 ) {
				$this->fatalError(
					sprintf(
						"Verification failed: WAN validation hash '%s' is volatile/expired (curTTL=%s).\n",
						$hashKey,
						var_export( $curTTL, true )
					)
				);
			}

			$overrideKeys = [];
			foreach ( $blob as $key => $val ) {
				if ( isset( self::ADMIN_KEYS[$key] ) || $val === '!NONEXISTENT' ) {
					continue;
				}
				$overrideKeys[] = $contLang->lcfirst( (string)$key );
			}
			sort( $overrideKeys );
			$sample = array_slice( $overrideKeys, 0, 12 );

			$this->output(
				sprintf(
					"Verified MessageCache(%s): hash=%s (non-volatile), %d system-message overrides cached%s.\n",
					$contLangCode,
					substr( $blob['HASH'], 0, 12 ),
					count( $overrideKeys ),
					$sample ? ' (sample: ' . implode( ', ', $sample ) . ')' : ''
				)
			);
		}

		// 5. Purge ResourceLoader MessageBlobStore AFTER MessageCache is verified healthy.
		// WANObjectCache::makeCheckPurgeValue() truncates check-key timestamps to integer
		// seconds while cached RL blobs retain fractional timestamps; cross the next
		// whole-second boundary so any stale blob generated earlier in the same second is
		// guaranteed to be invalidated.
		if ( !$skipBlobStore ) {
			$this->waitForNextWholeSecond();
			$blobWatch = $wanCache->watchErrors();
			// Same key and holdoff as MessageBlobStore::clearGlobalCacheEntry(), called
			// directly so we can check the boolean return value and fail closed on error.
			$okBlobPurge = $wanCache->touchCheckKey(
				$wanCache->makeGlobalKey( 'resourceloader-messageblob' ),
				WANObjectCache::HOLDOFF_TTL_NONE
			);
			$this->assertNoCacheError( $wanCache, $blobWatch, 'MessageBlobStore purge' );
			if ( !$okBlobPurge ) {
				$this->fatalError( "Failed to touch global MessageBlobStore check key.\n" );
			}
			$this->output( "Purged ResourceLoader MessageBlobStore.\n" );
		}
	}

	/**
	 * Wait until wall-clock time advances past the current integer second.
	 */
	private function waitForNextWholeSecond(): void {
		$targetSec = (int)floor( microtime( true ) ) + 1;
		while ( true ) {
			$now = microtime( true );
			if ( (int)floor( $now ) >= $targetSec ) {
				return;
			}
			$remainingUs = (int)ceil( ( $targetSec - $now ) * 1_000_000 );
			usleep( max( 10_000, min( 250_000, $remainingUs + 5_000 ) ) );
		}
	}

	/**
	 * Parse, canonicalize, and strictly validate comma-separated language codes from --lang.
	 *
	 * @param string $rawOpt
	 * @param string $contLangCode
	 * @param array<string,string> $definedLangs
	 * @param LanguageNameUtils $langNameUtils
	 * @return string[]
	 */
	private function parseExplicitLanguages(
		string $rawOpt,
		string $contLangCode,
		array $definedLangs,
		LanguageNameUtils $langNameUtils
	): array {
		$langs = [];
		foreach ( explode( ',', $rawOpt ) as $raw ) {
			$token = trim( $raw );
			if ( $token === '' ) {
				continue;
			}
			if ( str_starts_with( $token, '-' ) ) {
				$this->fatalError(
					"Invalid language code '$token' (looks like an option flag — pass --lang=<codes>).\n"
				);
			}
			$code = LanguageCode::replaceDeprecatedCodes(
				LanguageCode::bcp47ToInternal( strtolower( $token ) )
			);
			$isDefined = $code === $contLangCode || isset( $definedLangs[$code] );
			if ( !$langNameUtils->isValidBuiltInCode( $code ) || !$isDefined ) {
				$this->fatalError( "Unknown or invalid language code: '$token'\n" );
			}
			$langs[$code] = true;
		}

		$targetLangs = array_keys( $langs );
		if ( !$targetLangs ) {
			$this->fatalError( "No valid language codes supplied to --lang.\n" );
		}
		return $targetLangs;
	}

	/**
	 * Collect content language, its fallback chain, and any defined language codes with
	 * MediaWiki:<Key>/<lang> subpages in the database.
	 *
	 * @param string $contLangCode
	 * @param \MediaWiki\Languages\LanguageFallback $langFallback
	 * @param array<string,string> $definedLangs
	 * @return string[]
	 */
	private function discoverActiveLanguages(
		string $contLangCode,
		$langFallback,
		array $definedLangs
	): array {
		$langs = [ $contLangCode => true ];
		foreach ( $langFallback->getAll( $contLangCode ) as $fbCode ) {
			$langs[$fbCode] = true;
		}

		$dbr = $this->getReplicaDB();
		$titles = $dbr->newSelectQueryBuilder()
			->select( 'page_title' )
			->from( 'page' )
			->where( [
				'page_namespace' => NS_MEDIAWIKI,
				'page_is_redirect' => 0,
				$dbr->expr(
					'page_title',
					IExpression::LIKE,
					new LikeValue( $dbr->anyString(), '/', $dbr->anyString() )
				),
			] )
			->caller( __METHOD__ )
			->fetchFieldValues();

		foreach ( $titles as $title ) {
			$pos = strrpos( $title, '/' );
			if ( $pos === false ) {
				continue;
			}
			$suffix = substr( $title, $pos + 1 );
			if ( $suffix !== '' && isset( $definedLangs[$suffix] ) ) {
				$langs[$suffix] = true;
			}
		}

		return array_keys( $langs );
	}

	/**
	 * Fail if a BagOStuff or WANObjectCache recorded an I/O error since $watchPoint.
	 *
	 * @param BagOStuff|WANObjectCache $cache
	 * @param int $watchPoint
	 * @param string $context
	 */
	private function assertNoCacheError( BagOStuff|WANObjectCache $cache, int $watchPoint, string $context ): void {
		$err = $cache->getLastError( $watchPoint );
		if ( $err !== BagOStuff::ERR_NONE ) {
			$this->fatalError( "$context failed with cache error code $err.\n" );
		}
	}
}

// @codeCoverageIgnoreStart
$maintClass = PurgeMessageCache::class;
require_once RUN_MAINTENANCE_IF_MAIN;
// @codeCoverageIgnoreEnd
