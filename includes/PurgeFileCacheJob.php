<?php
/**
 * @license GPL-2.0-or-later
 * @file
 */

namespace MediaWiki\Extension\FileUploadCloudflareCacheManager;

use MediaWiki\Config\Config;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\JobQueue\Job;
use MediaWiki\Logger\LoggerFactory;
use Psr\Log\LoggerInterface;

/**
 * Asynchronous job that purges exact URLs from Cloudflare in batches of up to
 * 30 URLs per request (Cloudflare API limit for file purge requests).
 */
class PurgeFileCacheJob extends Job {

	public const JOB_NAME = 'cloudflarePurgeFileCache';

	private const LOGGER_CHANNEL = 'FileUploadCloudflareCacheManager';
	private const MAX_URLS_PER_REQUEST = 30;
	private const REQUEST_TIMEOUT_SECONDS = 10;
	private const CONNECT_TIMEOUT_SECONDS = 5;

	private Config $config;
	private HttpRequestFactory $httpRequestFactory;
	private LoggerInterface $logger;

	public function __construct(
		array $params,
		Config $config,
		HttpRequestFactory $httpRequestFactory
	) {
		parent::__construct( self::JOB_NAME, $params );
		$this->config = $config;
		$this->httpRequestFactory = $httpRequestFactory;
		$this->logger = LoggerFactory::getInstance( self::LOGGER_CHANNEL );
	}

	/**
	 * @inheritDoc
	 */
	public function run() {
		$fileName = (string)( $this->params['fileName'] ?? '' );
		$debug = (bool)$this->config->get( 'CloudflareCacheManagerDebugLog' );

		if ( !$this->config->get( 'CloudflareCacheManagerEnabled' ) ) {
			if ( $debug ) {
				$this->logger->debug(
					'Skipping job for {file}: CloudflareCacheManagerEnabled is false.',
					[ 'file' => $fileName ]
				);
			}
			return true;
		}

		$zoneId = trim( (string)$this->config->get( 'CloudflareCacheManagerZoneId' ) );
		$apiToken = trim( (string)$this->config->get( 'CloudflareCacheManagerApiToken' ) );

		if ( $zoneId === '' || $apiToken === '' ) {
			$this->logger->warning(
				'Skipping job for {file}: missing Zone ID or API token.',
				[ 'file' => $fileName ]
			);
			return true;
		}

		if ( !preg_match( '/^[a-zA-Z0-9]+$/', $zoneId ) ) {
			$this->logger->error(
				'Skipping job for {file}: invalid Cloudflare Zone ID format.',
				[ 'file' => $fileName ]
			);
			return true;
		}

		$rawUrls = $this->params['urls'] ?? [];
		if ( !is_array( $rawUrls ) ) {
			$this->logger->warning(
				'Skipping job for {file}: urls parameter is not an array.',
				[ 'file' => $fileName ]
			);
			return true;
		}

		$urls = array_values( array_unique( array_filter(
			array_map(
				static fn ( $url ): string => is_string( $url ) ? trim( $url ) : '',
				$rawUrls
			),
			static fn ( string $url ): bool => (bool)preg_match( '#^https?://#i', $url )
		) ) );

		if ( !$urls ) {
			if ( $debug ) {
				$this->logger->debug(
					'No valid absolute URLs to purge for {file}.',
					[ 'file' => $fileName ]
				);
			}
			return true;
		}

		$endpoint = "https://api.cloudflare.com/client/v4/zones/{$zoneId}/purge_cache";
		$batches = array_chunk( $urls, self::MAX_URLS_PER_REQUEST );
		$batchCount = count( $batches );

		foreach ( $batches as $index => $batch ) {
			$this->sendBatch( $endpoint, $apiToken, $fileName, $batch, $index + 1, $batchCount, $debug );
		}

		// Always return true so transient API errors do not stall the job queue.
		return true;
	}

	/**
	 * Send a single batch (max 30 URLs) to Cloudflare's purge_cache endpoint.
	 *
	 * @param string $endpoint
	 * @param string $apiToken
	 * @param string $fileName
	 * @param string[] $batch
	 * @param int $batchNumber
	 * @param int $batchCount
	 * @param bool $debug
	 */
	private function sendBatch(
		string $endpoint,
		string $apiToken,
		string $fileName,
		array $batch,
		int $batchNumber,
		int $batchCount,
		bool $debug
	): void {
		$payload = json_encode(
			[ 'files' => array_values( $batch ) ],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);

		if ( $payload === false ) {
			$this->logger->error(
				'Failed to JSON-encode purge batch {batch}/{total} for {file}.',
				[
					'batch' => $batchNumber,
					'total' => $batchCount,
					'file' => $fileName,
				]
			);
			return;
		}

		$request = $this->httpRequestFactory->create(
			$endpoint,
			[
				'method' => 'POST',
				'postData' => $payload,
				'timeout' => self::REQUEST_TIMEOUT_SECONDS,
				'connectTimeout' => self::CONNECT_TIMEOUT_SECONDS,
			],
			__METHOD__
		);
		$request->setHeader( 'Authorization', 'Bearer ' . $apiToken );
		$request->setHeader( 'Content-Type', 'application/json' );

		$status = $request->execute();
		$httpStatus = $request->getStatus();
		$responseBody = (string)$request->getContent();
		$decoded = json_decode( $responseBody, true );
		$cfSuccess = is_array( $decoded ) && ( $decoded['success'] ?? false ) === true;

		if ( $debug ) {
			$this->logger->debug(
				'Cloudflare purge batch {batch}/{total} for {file}: HTTP {httpStatus}, success={cfSuccess}, urls={urls}, response={response}',
				[
					'batch' => $batchNumber,
					'total' => $batchCount,
					'file' => $fileName,
					'httpStatus' => $httpStatus,
					'cfSuccess' => $cfSuccess ? 'true' : 'false',
					'urls' => $batch,
					'response' => $responseBody,
				]
			);
		}

		if ( !$status->isOK() || $httpStatus < 200 || $httpStatus >= 300 || !$cfSuccess ) {
			$this->logger->warning(
				'Cloudflare purge batch {batch}/{total} failed for {file}: HTTP {httpStatus}, response={response}',
				[
					'batch' => $batchNumber,
					'total' => $batchCount,
					'file' => $fileName,
					'httpStatus' => $httpStatus,
					'response' => $responseBody,
					'errors' => is_array( $decoded ) ? ( $decoded['errors'] ?? [] ) : [],
				]
			);
		}
	}
}
