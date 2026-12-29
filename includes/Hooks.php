<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Extension\FileUploadCloudflareCacheManager;

use MediaWiki\Config\Config;
use MediaWiki\FileRepo\File\FileSelectQueryBuilder;
use MediaWiki\FileRepo\File\LocalFile;
use MediaWiki\Hook\UploadCompleteHook;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use Psr\Log\LoggerInterface;
use Throwable;
use Wikimedia\FileBackend\FileBackendError;

/**
 * Handles UploadComplete events for overwritten files by removing stale local
 * thumbnails and queuing an asynchronous Cloudflare exact-URL purge job.
 */
class Hooks implements UploadCompleteHook {

	private const LOGGER_CHANNEL = 'FileUploadCloudflareCacheManager';

	private Config $config;
	private JobQueueGroup $jobQueueGroup;
	private LoggerInterface $logger;

	public function __construct(
		Config $config,
		JobQueueGroup $jobQueueGroup
	) {
		$this->config = $config;
		$this->jobQueueGroup = $jobQueueGroup;
		$this->logger = LoggerFactory::getInstance( self::LOGGER_CHANNEL );
	}

	/**
	 * @inheritDoc
	 */
	public function onUploadComplete( $uploadBase ) {
		if ( !$this->config->get( 'CloudflareCacheManagerEnabled' ) ) {
			return;
		}

		$zoneId = trim( (string)$this->config->get( 'CloudflareCacheManagerZoneId' ) );
		$apiToken = trim( (string)$this->config->get( 'CloudflareCacheManagerApiToken' ) );
		if ( $zoneId === '' || $apiToken === '' ) {
			$this->logger->warning(
				'Skipping Cloudflare purge: Zone ID or API token is not configured.'
			);
			return;
		}

		$file = $uploadBase->getLocalFile();
		if ( !( $file instanceof LocalFile ) || !$file->exists() ) {
			return;
		}

		$fileName = $file->getName();
		$debug = (bool)$this->config->get( 'CloudflareCacheManagerDebugLog' );

		if ( !$this->isOverwrite( $file ) ) {
			if ( $debug ) {
				$this->logger->debug(
					'Skipping non-overwrite upload for {file}.',
					[ 'file' => $fileName ]
				);
			}
			return;
		}

		$baseUrl = $this->resolveBaseUrl();
		if ( $baseUrl === '' ) {
			$this->logger->warning(
				'Skipping Cloudflare purge for {file}: unable to determine base URL.',
				[ 'file' => $fileName ]
			);
			return;
		}

		$thumbFiles = $this->collectThumbFiles( $file );

		if ( $this->config->get( 'CloudflareCacheManagerPurgeLocalThumbs' ) && $thumbFiles ) {
			$this->purgeLocalThumbs( $file, $thumbFiles, $debug );
		}

		$purgeFilePage = (bool)$this->config->get( 'CloudflareCacheManagerPurgeFilePage' );
		$urls = $this->buildPurgeUrls( $file, $thumbFiles, $baseUrl, $purgeFilePage );

		if ( !$urls ) {
			if ( $debug ) {
				$this->logger->debug(
					'No purge URLs collected for overwritten file {file}.',
					[ 'file' => $fileName ]
				);
			}
			return;
		}

		if ( $debug ) {
			$this->logger->debug(
				'Queuing {job} for {file} with {count} URL(s): {urls}',
				[
					'job' => PurgeFileCacheJob::JOB_NAME,
					'file' => $fileName,
					'count' => count( $urls ),
					'urls' => $urls,
				]
			);
		}

		$this->enqueuePurgeJob( $file, $fileName, $urls, $debug );
	}

	/**
	 * Check whether the uploaded file overwrote at least one prior version.
	 *
	 * Uses FileSelectQueryBuilder::newForOldFile() on the primary DB so it works
	 * across both legacy (oldimage) and normalized (file/filerevision) schemas
	 * without replica lag immediately after upload.
	 */
	private function isOverwrite( LocalFile $file ): bool {
		$repo = $file->getRepo();
		$dbw = $repo->getPrimaryDB();

		$row = FileSelectQueryBuilder::newForOldFile( $dbw, [ 'omit-lazy' ] )
			->where( [ 'oi_name' => $file->getName() ] )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchRow();

		return $row !== false;
	}

	/**
	 * Collect all existing thumbnail/variant relative paths inside the file's
	 * hash directory in thumb storage (including nested subdirectories).
	 *
	 * @return string[] Relative paths using forward slashes (e.g. "120px-Foo.png")
	 */
	private function collectThumbFiles( LocalFile $file ): array {
		$thumbRel = $file->getThumbRel( false );
		if ( !is_string( $thumbRel ) || $thumbRel === '' || !$this->isSafeRelativePath( $thumbRel ) ) {
			return [];
		}

		$thumbDir = $file->getThumbPath();
		if ( !is_string( $thumbDir ) || $thumbDir === '' ) {
			return [];
		}

		$backend = $file->getRepo()->getBackend();
		$files = [];

		try {
			$iterator = $backend->getFileList( [
				'dir' => $thumbDir,
				'forWrite' => true,
			] );
			if ( $iterator !== null ) {
				foreach ( $iterator as $relPath ) {
					$relPath = str_replace( '\\', '/', ltrim( (string)$relPath, '/' ) );
					if ( $this->isSafeRelativePath( $relPath ) ) {
						$files[] = $relPath;
					}
				}
			}
		} catch ( FileBackendError $e ) {
			$this->logger->warning(
				'Failed to list thumbnails for {file} in {dir}: {error}',
				[
					'file' => $file->getName(),
					'dir' => $thumbDir,
					'error' => $e->getMessage(),
				]
			);
		}

		return array_values( array_unique( $files ) );
	}

	/**
	 * Delete collected local thumbnail files and clean empty directories
	 * strictly inside the file's own thumb directory.
	 *
	 * @param LocalFile $file
	 * @param string[] $thumbFiles
	 * @param bool $debug
	 */
	private function purgeLocalThumbs( LocalFile $file, array $thumbFiles, bool $debug ): void {
		$repo = $file->getRepo();
		$thumbDir = rtrim( (string)$file->getThumbPath(), '/' );
		if ( $thumbDir === '' ) {
			return;
		}

		$storagePaths = [];
		$subDirs = [];

		foreach ( $thumbFiles as $relPath ) {
			if ( !$this->isSafeRelativePath( $relPath ) ) {
				continue;
			}
			$storagePaths[] = $thumbDir . '/' . $relPath;

			$dir = dirname( $relPath );
			while ( $dir !== '.' && $dir !== '' && $dir !== '/' ) {
				$subDirs[$dir] = true;
				$dir = dirname( $dir );
			}
		}

		if ( !$storagePaths ) {
			return;
		}

		$deleteStatus = $repo->quickPurgeBatch( $storagePaths );
		if ( !$deleteStatus->isOK() ) {
			$this->logger->warning(
				'Errors while deleting local thumbnails for {file}: {errors}',
				[
					'file' => $file->getName(),
					'errors' => $deleteStatus->getMessages(),
				]
			);
		}

		// Clean nested variant subdirectories deepest-first, then the base thumb dir.
		$dirList = array_keys( $subDirs );
		usort(
			$dirList,
			static fn ( string $a, string $b ): int => substr_count( $b, '/' ) <=> substr_count( $a, '/' )
				?: strcmp( $b, $a )
		);

		foreach ( $dirList as $subDir ) {
			$repo->quickCleanDir( $thumbDir . '/' . $subDir );
		}
		$repo->quickCleanDir( $thumbDir );

		if ( $debug ) {
			$this->logger->debug(
				'Removed {count} local thumbnail file(s) for {file}: {paths}',
				[
					'count' => count( $storagePaths ),
					'file' => $file->getName(),
					'paths' => $storagePaths,
				]
			);
		}
	}

	/**
	 * Build the deduplicated list of absolute URLs to purge in Cloudflare.
	 *
	 * @param LocalFile $file
	 * @param string[] $thumbFiles
	 * @param string $baseUrl
	 * @param bool $purgeFilePage
	 * @return string[]
	 */
	private function buildPurgeUrls(
		LocalFile $file,
		array $thumbFiles,
		string $baseUrl,
		bool $purgeFilePage
	): array {
		$urls = [];

		// 1. Original file URL.
		$urls[] = $this->toAbsoluteUrl( $file->getUrl(), $baseUrl );

		// 2. Optional File:<DBkey> description page URL.
		if ( $purgeFilePage ) {
			$title = $file->getTitle();
			if ( $title !== null ) {
				$urls[] = $this->toAbsoluteUrl( $title->getLocalURL(), $baseUrl );
			}
		}

		// 3. Every existing thumbnail/variant URL, preserving subdirectory slashes.
		$thumbBaseUrl = rtrim( $this->toAbsoluteUrl( $file->getThumbUrl( false ), $baseUrl ), '/' );
		if ( $thumbBaseUrl !== '' ) {
			foreach ( $thumbFiles as $relPath ) {
				$segments = explode( '/', $relPath );
				$encodedPath = implode( '/', array_map( 'rawurlencode', $segments ) );
				$urls[] = $thumbBaseUrl . '/' . $encodedPath;
			}
		}

		$urls = array_values( array_unique( array_filter(
			$urls,
			static fn ( string $url ): bool => (bool)preg_match( '#^https?://#i', $url )
		) ) );

		return $urls;
	}

	/**
	 * Push the purge job after transaction commit (or immediately if idle) so
	 * job queue errors cannot roll back or block the upload transaction.
	 *
	 * @param LocalFile $file
	 * @param string $fileName
	 * @param string[] $urls
	 * @param bool $debug
	 */
	private function enqueuePurgeJob(
		LocalFile $file,
		string $fileName,
		array $urls,
		bool $debug
	): void {
		$jobSpec = new JobSpecification(
			PurgeFileCacheJob::JOB_NAME,
			[
				'fileName' => $fileName,
				'urls' => $urls,
			]
		);

		$dbw = $file->getRepo()->getPrimaryDB();
		$jobQueueGroup = $this->jobQueueGroup;
		$logger = $this->logger;

		$dbw->onTransactionCommitOrIdle(
			static function () use ( $jobQueueGroup, $jobSpec, $fileName, $logger, $debug ): void {
				try {
					$jobQueueGroup->push( $jobSpec );
					if ( $debug ) {
						$logger->debug(
							'Pushed {job} job for {file}.',
							[
								'job' => PurgeFileCacheJob::JOB_NAME,
								'file' => $fileName,
							]
						);
					}
				} catch ( Throwable $e ) {
					$logger->error(
						'Failed to push {job} job for {file}: {error}',
						[
							'job' => PurgeFileCacheJob::JOB_NAME,
							'file' => $fileName,
							'error' => $e->getMessage(),
						]
					);
				}
			},
			__METHOD__
		);
	}

	/**
	 * Resolve the configured base URL, falling back to $wgCanonicalServer and $wgServer.
	 */
	private function resolveBaseUrl(): string {
		$candidates = [
			(string)$this->config->get( 'CloudflareCacheManagerBaseUrl' ),
			(string)$this->config->get( MainConfigNames::CanonicalServer ),
			(string)$this->config->get( MainConfigNames::Server ),
		];

		foreach ( $candidates as $candidate ) {
			$candidate = rtrim( trim( $candidate ), '/' );
			if ( $candidate === '' ) {
				continue;
			}
			if ( str_starts_with( $candidate, '//' ) ) {
				return 'https:' . $candidate;
			}
			return $candidate;
		}

		return '';
	}

	/**
	 * Resolve a relative or protocol-relative URL against the base URL.
	 */
	private function toAbsoluteUrl( string $url, string $baseUrl ): string {
		$url = trim( $url );
		if ( $url === '' ) {
			return '';
		}
		if ( preg_match( '#^https?://#i', $url ) ) {
			return $url;
		}
		if ( str_starts_with( $url, '//' ) ) {
			$scheme = parse_url( $baseUrl, PHP_URL_SCHEME ) ?: 'https';
			return $scheme . ':' . $url;
		}
		if ( str_starts_with( $url, '/' ) ) {
			return $baseUrl . $url;
		}
		return $baseUrl . '/' . $url;
	}

	/**
	 * Guard against path traversal or invalid segments in relative storage paths.
	 */
	private function isSafeRelativePath( string $relPath ): bool {
		if (
			$relPath === '' ||
			str_contains( $relPath, "\0" ) ||
			str_contains( $relPath, '\\' ) ||
			str_starts_with( $relPath, '/' )
		) {
			return false;
		}

		foreach ( explode( '/', $relPath ) as $segment ) {
			if ( $segment === '' || $segment === '.' || $segment === '..' ) {
				return false;
			}
		}

		return true;
	}
}
