<?php declare(strict_types=1);

namespace Kingsoft\Http;

/**
 * RequestMethods
 */
enum RequestMethod: string
{
  case Options = "OPTIONS";
  case Get     = "GET";
  case Post    = "POST";
  case Put     = "PUT";
  case Delete  = "DELETE";
  case Patch   = "PATCH";
  case Head    = "HEAD";

}
/**
 * Request class - Facade for the request
 */
readonly class Request implements \Psr\Log\LoggerAwareInterface
{
  /** Filter operators passed through as the first character of a query value (^ is translated to &) */
  public const FILTER_OPERATORS = '=!<>&~';

  /** @var int $maxAge max age for the OPTIONS request */
  protected int $maxAge;
  /**
   * setMaxAge set the max age for the preflight cachcing
   *
   * @deprecated The value is not used. Pass the max age to the Rest
   *             constructor ($controlMaxAge) and read it with getMaxAge().
   * @param  int $maxAge max age in seconds
   * @return self
   */
  public function setMaxAge( int $maxAge ): self
  {
    $this->maxAge = $maxAge;
    return $this;
  }
  /** @var RequestMethod $method that is requested */
  public RequestMethod $method;
  /** @var string $resource name of the requested resource */
  public string $resource;
  /** @var int $offset offset in the resrouce list */
  public int $offset;
  /** @var int $limit max number of resrouces */
  public int $limit;
  /** @var int|string|null $id id of the requested resource */
  public int|string|null $id;
  /** @var array|null $query query parameters as key value array */
  public array|null $query;
  /** @var array|null $payload payload of the request */
  public array|null $payload;
  /** @var string[]|null $ifMatch entity tags from If-Match, ['*'] for any, null if absent */
  public ?array $ifMatch;
  /** @var string[]|null $ifNoneMatch entity tags from If-None-Match, ['*'] for any, null if absent */
  public ?array $ifNoneMatch;

  /**
   * Summary of __construct
   * @param $allowedEndpoints Array of allowed endpoints
   * @param $allowedMethods Allowed methods (comma separated)
   * @param $allowedOrigin Allowed origin
   * @param $skipPathParts Number of path parts to skip
   */
  public function __construct(
    protected array $allowedEndpoints,
    protected ?string $allowedMethods = 'GET,POST,PUT,DELETE,PATCH,OPTIONS',
    protected ?string $allowedOrigin = '*',
    protected ?int $skipPathParts = 0
  ) {
  }
  /**
   * Parse the request method
   */
  protected function parseMethod(): bool
  {
    $requestMethod = $_SERVER["REQUEST_METHOD"] ?? '';
    $method        = RequestMethod::tryFrom( $requestMethod );
    if( null === $method ) {
      // RFC 9110 §15.6.2: 501 for a method the server does not recognize
      $this->logger->notice( "Method not implemented: " . $requestMethod );
      Response::sendStatusCode( StatusCode::NotImplemented );
      Response::sendMessage(
        StatusCode::toString( StatusCode::NotImplemented ),
        StatusCode::NotImplemented,
        "Method {$requestMethod} not implemented"
      );
      return false;
    }
    $this->method          = $method;
    $requestInfo['method'] = $this->method;
    $this->logger->debug( "Request received", $requestInfo );

    if( !$this->isMethodAllowed() ) {
      // RFC 9110 §15.5.6: a 405 response MUST include an Allow header
      $this->logger->notice( "Method not allowed: " . $this->method->value, [ 'allowed' => $this->allowedMethods ] );
      header( 'Allow: ' . implode( ', ', $this->getAllowedMethods() ) );
      Response::sendStatusCode( StatusCode::MethodNotAllowed );
      Response::sendMessage(
        StatusCode::toString( StatusCode::MethodNotAllowed ),
        StatusCode::MethodNotAllowed,
        "Method {$this->method->value} not allowed"
      );
      return false;
    }
    return true;
  }

  /**
   * Parse the request and set the properties
   */
  private function parseRequest(): bool
  {
    /**
     * get the endpoint from the request
     * e.g. /api/index.php/<endpoint>[/<id>] or /api/index.php/<endpoint>?<query>
     * $uri[0] is always empty, $uri[1] is the endpoint
     */
    if( null === $path = parse_url( str_replace( '\\\\', '\\', $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) ) {
      $this->logger->alert( "URL parse error", [ 'url' => $_SERVER['REQUEST_URI'] ] );
      Response::sendStatusCode( StatusCode::BadRequest );
      Response::sendMessage(
        StatusCode::toString( StatusCode::BadRequest ),
        StatusCode::BadRequest->value,
        "Could not parse '" . $_SERVER['REQUEST_URI'] . "'"
      );
      return false;
    }
    $uri = explode( '/', $path );
    // remove the first empty element and additional path parts
    for( $i = 0; $i <= $this->skipPathParts; $i++ ) {
      array_shift( $uri );
    }
    $this->logger->debug( "URI parsed", [ 'uri' => $uri ] );
    $this->parseResource( implode( '/', $uri ) );

    $requestInfo['resource'] = $this->resource;
    $requestInfo['offset']   = $this->offset;
    $requestInfo['limit']    = $this->limit;

    if( !$this->isResourceValid() ) {
      $this->logger->info( "Invalid resource", $requestInfo );

      Response::sendStatusCode( StatusCode::BadRequest );
      Response::sendMessage( "unknown resource", StatusCode::BadRequest, "Resource '{$this->resource}' invalid" );
      return false;
    }
    $this->logger->debug( "Resource parsed", $requestInfo );

    if( isset( $uri[1] ) && $uri[1] === '' ) {
      $this->logger->debug( "Empty ID", $requestInfo );
      unset( $uri[1] );
    }
    $this->id = $requestInfo['id'] = $uri[1] ?? null;
    if( $this->id )
      $this->logger->debug( "ResourceID parsed", $requestInfo );

    $queryString = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_QUERY );
    $this->query = $this->parseParameters( $queryString );

    if( $this->query ) {
      $requestInfo['query'] = $this->query;
      $this->logger->debug( "Query parsed", $requestInfo );
    }
    return true;
  }

  /**
   * Parse the payload from the request
   */
  private function parsePayload(): bool
  {
    $payload = json_decode( file_get_contents( 'php://input' ), true );
    // only a JSON object or array is a payload; a scalar body ("5", "\"x\"") is ignored
    if( $payload !== null && !is_array( $payload ) ) {
      $this->logger->debug( "Payload ignored, not a JSON object or array", [ 'type' => get_debug_type( $payload ) ] );
      $payload = null;
    }
    $this->payload = $payload;
    if( $this->payload ) {
      $requestInfo['payload'] = json_encode( $this->payload, JSON_UNESCAPED_SLASHES );
      $this->logger->debug( "Payload parsed", $requestInfo );
    }
    return true;
  }
  /**
   * Parse the api reqeust and call the method handler for the requested method
   */
  public function handleRequest(): bool
  {
    //header( 'Connection: Keep-Alive' );
    header( 'Access-Control-Allow-Methods: ' . $this->allowedMethods );
    header( 'Access-Control-Allow-Origin: ' . $this->allowedOrigin );

    if( !$this->parseMethod() ) {
      return false;
    }

    if( !$this->parseRequest() ) {
      return false;
    }

    if( !$this->parsePayload() ) {
      return false;
    }

    $this->parseConditionals();
    return true;
  }

  // #MARK: Conditional requests

  /**
   * Read the If-Match and If-None-Match headers
   */
  private function parseConditionals(): void
  {
    $this->ifMatch     = self::parseEntityTags( $_SERVER['HTTP_IF_MATCH'] ?? null );
    $this->ifNoneMatch = self::parseEntityTags( $_SERVER['HTTP_IF_NONE_MATCH'] ?? null );

    if( $this->ifMatch !== null || $this->ifNoneMatch !== null ) {
      $this->logger->debug( "Conditionals parsed", [ 'if-match' => $this->ifMatch, 'if-none-match' => $this->ifNoneMatch ] );
    }
  }

  /**
   * Split an If-Match / If-None-Match header into entity tags
   *
   * Tags are returned without quotes, weak tags keep their "W/" prefix:
   * '"a", W/"b"' gives ['a', 'W/b']. Unquoted tags (as sent back by clients
   * for the unquoted ETags of Response::sendPayload()) are accepted too.
   *
   * @return string[]|null null when the header is absent or empty
   */
  public static function parseEntityTags( ?string $header ): ?array
  {
    if( $header === null || trim( $header ) === '' ) {
      return null;
    }
    if( trim( $header ) === '*' ) {
      return [ '*' ];
    }
    preg_match_all( '/(W\/)?(?:"([^"]*)"|([^\s,"]+))/', $header, $matches, PREG_SET_ORDER );
    $tags = [];
    foreach( $matches as $match ) {
      $opaque = ( $match[2] ?? '' ) !== '' ? $match[2] : ( $match[3] ?? '' );
      $tags[] = $match[1] . $opaque;
    }
    return $tags ?: null;
  }

  /**
   * Check whether a list of entity tags matches the current one
   *
   * @param string[] $tags tags from the request header
   * @param ?string $current current tag of the resource, null if it does not exist
   * @param bool $strong strong comparison (If-Match) or weak (If-None-Match)
   */
  private static function entityTagsMatch( array $tags, ?string $current, bool $strong ): bool
  {
    if( $current === null ) {
      return false;
    }
    $currentWeak   = str_starts_with( $current, 'W/' );
    $currentOpaque = $currentWeak ? substr( $current, 2 ) : $current;

    foreach( $tags as $tag ) {
      if( $tag === '*' ) {
        return true;
      }
      $tagWeak   = str_starts_with( $tag, 'W/' );
      $tagOpaque = $tagWeak ? substr( $tag, 2 ) : $tag;
      if( $strong && ( $tagWeak || $currentWeak ) ) {
        continue;
      }
      if( $tagOpaque === $currentOpaque ) {
        return true;
      }
    }
    return false;
  }

  /**
   * Evaluate If-Match and If-None-Match against the current state of the
   * resource (RFC 9110 §13.2.2). Call it after handleRequest() and before
   * sending or changing the resource.
   *
   * - If-Match does not match: 412 Precondition Failed
   * - If-None-Match matches: 304 Not Modified for GET and HEAD,
   *   412 Precondition Failed for other methods
   *
   * Side effect: sends the response and exits when a precondition fails.
   *
   * @param ?string $currentEtag ETag of the resource as sent by
   *                             Response::sendPayload(), null if it does not exist
   */
  public function checkPreconditions( ?string $currentEtag ): void
  {
    $current = $currentEtag === null ? null : ( self::parseEntityTags( $currentEtag )[0] ?? null );

    if( isset( $this->ifMatch ) && !self::entityTagsMatch( $this->ifMatch, $current, true ) ) {
      $this->logger->info( "If-Match failed", [ 'if-match' => $this->ifMatch, 'etag' => $currentEtag ] );
      Response::sendStatusCode( StatusCode::PreconditionFailed );
      Response::sendMessage(
        StatusCode::toString( StatusCode::PreconditionFailed ),
        StatusCode::PreconditionFailed,
        "If-Match does not match the current resource"
      );
    }

    if( isset( $this->ifNoneMatch ) && self::entityTagsMatch( $this->ifNoneMatch, $current, false ) ) {
      if( $this->method === RequestMethod::Get || $this->method === RequestMethod::Head ) {
        $this->logger->debug( "If-None-Match matched, not modified", [ 'etag' => $currentEtag ] );
        header( 'ETag: ' . $currentEtag );
        Response::sendStatusCode( StatusCode::NotModified );
        exit( 0 );
      }
      $this->logger->info( "If-None-Match matched", [ 'if-none-match' => $this->ifNoneMatch, 'etag' => $currentEtag ] );
      Response::sendStatusCode( StatusCode::PreconditionFailed );
      Response::sendMessage(
        StatusCode::toString( StatusCode::PreconditionFailed ),
        StatusCode::PreconditionFailed,
        "If-None-Match matches the current resource"
      );
    }
  }

  /**
   * Check if the requested resource is available
   */
  protected function isResourceValid(): bool
  {
    return $this->resource and in_array( $this->resource, $this->allowedEndpoints );
  }
  /**
   * Check if the requested method is allowed
   */
  protected function isMethodAllowed(): bool
  {
    return in_array( $this->method->value, $this->getAllowedMethods() );
  }
  /**
   * Get the allowed methods as a list of upper case method names
   *
   * @return string[]
   */
  public function getAllowedMethods(): array
  {
    return array_values( array_filter(
      array_map( fn( $m ) => strtoupper( trim( $m ) ), explode( ',', $this->allowedMethods ?? '' ) ),
      fn( $m ) => $m !== ''
    ) );
  }
  /**
   * Parse the query string and return an array of key=>value pairs
   *
   * The first character of a value selects the operator:
   * * `=` equal, `!` not equal, `<` smaller, `>` greater
   * * `^` bitwise and (translated to `&`, which separates parameters in a
   *   URL; an encoded `%26` works too)
   * * `~` IN, a comma separated list of values
   * * anything else: like, with `*` as wildcard (translated to `%`)
   *
   * Values keep their operator prefix (like gets `*`), e.g. name=>5 gives
   * [ 'name' => '>5' ] and name=bo* gives [ 'name' => '*bo%' ].
   */
  private function parseParameters( ?string $queryString ): array
  {
    $result = [];
    if( !is_null( $queryString ) ) {
      // parse the query string
      foreach( explode( '&', $queryString ) as $param ) {
        $keyvalue = explode( '=', $param, 2 ); // a value may start with the = operator
        if( count( $keyvalue ) !== 2 ) {
          Response::sendStatusCode( StatusCode::BadRequest );
          Response::sendMessage(
            StatusCode::toString( StatusCode::BadRequest ),
            StatusCode::BadRequest->value,
            "Could not parse param '$param'" );
        }

        $keyvalue[1] = urldecode( $keyvalue[1] );
        $operator    = substr( $keyvalue[1], 0, 1 );
        if( $operator === '^' ) { // bitwise and, & cannot be used unencoded in a URL
          $result[ $keyvalue[0] ] = '&' . substr( $keyvalue[1], 1 );
        } elseif( $operator !== '' && false !== strpos( self::FILTER_OPERATORS, $operator ) ) { // special selects
          $result[ $keyvalue[0] ] = $keyvalue[1];
        } else {
          $result[ $keyvalue[0] ] = '*' . str_replace( '*', '%', $keyvalue[1] ); // use the like operator
        }
      }
      return $result;
    } else {
      return [];
    }
  }

  /**
   * Parse the resource from request
   */
  private function parseResource( string $rawResource )
  {
    $regexp = "/(?'resource'\w*)(\[(?'offset'\d*)(\,(?'limit'\d*)\])?)?(?'query'.*)$/";

    if( !preg_match( $regexp, $rawResource, $matches ) ) {
      $this->logger->debug( "regexp not matched, normal endpoint", [ 'resource' => $rawResource ] );
      $this->resource = $rawResource;
      $this->offset   = 0;
      $this->limit    = 0;

    } else {
      $this->logger->debug( "regexp match", $matches );
      $this->resource = $matches['resource'];
      $this->offset   = (int) $matches['offset'];
      $this->limit    = (int) $matches['limit'] ?? 0;

    }
  }
  protected \Psr\Log\LoggerInterface $logger;
  /**
   * Replace the null logger with a real logger
   */
  public function setLogger( \Psr\Log\LoggerInterface $logger ): void
  {
    $this->logger = $logger;
  }
}
