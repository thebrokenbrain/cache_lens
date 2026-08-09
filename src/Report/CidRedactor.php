<?php

declare(strict_types=1);

namespace Drupal\cache_lens\Report;

/**
 * Removes sensitive values from cache IDs before they are stored.
 *
 * Cache context values end up verbatim inside cache IDs, and several of them
 * carry the raw request: the cookie header contains the session cookie, the
 * headers context contains Authorization, and query arguments contain whatever
 * the visitor typed. A diagnostics page that displays them would be a
 * disclosure vector, so the value is replaced by a stable short hash. The
 * fragmentation report only needs to tell values apart, never to read them.
 */
final class CidRedactor {

  /**
   * Context token prefixes whose values are never displayed.
   */
  private const SENSITIVE = [
    'cookies',
    'headers',
    'session',
    'ip',
    'url.query_args',
    'url.path',
    'url.site',
    'url',
    'user.permissions',
    'private_temp_store',
  ];

  /**
   * Constructs a CidRedactor.
   *
   * @param bool $enabled
   *   Whether redaction is applied. Turning it off is a deliberate choice for
   *   a development environment.
   * @param array $extraTokens
   *   Additional context tokens to treat as sensitive.
   */
  public function __construct(
    private readonly bool $enabled = TRUE,
    private readonly array $extraTokens = [],
  ) {}

  /**
   * Route names whose path carries a secret rather than an identifier.
   *
   * A one-time login link is a credential written into the URL. It reaches the
   * sample through the request path, which is not a cache ID and so never
   * passed through the redaction below; the report then displayed a working
   * password reset link to anyone allowed to read it.
   */
  private const SECRET_ROUTES = [
    'user.reset' => TRUE,
    'user.reset.form' => TRUE,
    'user.reset.login' => TRUE,
  ];

  /**
   * Length beyond which an opaque path segment is treated as a secret.
   *
   * Long enough that ordinary URL aliases are left alone, since an alias is
   * words and hyphens rather than mixed-case letters and digits.
   */
  private const OPAQUE_SEGMENT_LENGTH = 20;

  /**
   * Redacts the secrets a request path can carry.
   *
   * The path is kept because it is how a reader recognises the page, so this
   * replaces only the parts that cannot be anything but a secret: the tail of
   * the routes core builds one-time links with, and any segment that is long
   * and opaque enough to be a token rather than a name.
   *
   * @param string $path
   *   The request path.
   * @param string $route
   *   The route name, when one was matched.
   *
   * @return string
   *   The path with any credential replaced by a short stable hash.
   */
  public function redactPath(string $path, string $route = ''): string {
    if (!$this->enabled || $path === '') {
      return $path;
    }

    $segments = explode('/', $path);
    $secretRoute = isset(self::SECRET_ROUTES[$route]);

    foreach ($segments as $index => $segment) {
      // On a one-time login route everything after the user id is the
      // credential, and the route is the reliable signal: the timestamp and
      // the hash have no shape a pattern could depend on. The trailing
      // "/login" is kept, because it is a fixed word rather than a secret and
      // it is how a reader tells the two ends of that flow apart.
      $isSecret = ($secretRoute && $index > 3 && !$this->looksLikeWord($segment))
        || $this->looksOpaque($segment);

      if ($isSecret) {
        $segments[$index] = '#' . substr(hash('xxh3', $segment), 0, 8);
      }
    }

    return implode('/', $segments);
  }

  /**
   * Decides whether a path segment is a fixed word rather than a value.
   *
   * @param string $segment
   *   One path segment.
   *
   * @return bool
   *   TRUE when the segment is a lowercase word core put in the route itself.
   */
  private function looksLikeWord(string $segment): bool {
    return preg_match('/^[a-z][a-z-]*$/', $segment) === 1;
  }

  /**
   * Decides whether a path segment is a token rather than a name.
   *
   * @param string $segment
   *   One path segment.
   *
   * @return bool
   *   TRUE when the segment can only be an opaque generated value.
   */
  private function looksOpaque(string $segment): bool {
    if (strlen($segment) < self::OPAQUE_SEGMENT_LENGTH) {
      return FALSE;
    }

    // Mixed case together with digits is what a generated token looks like and
    // what a hand-written alias does not.
    return preg_match('/^[A-Za-z0-9_-]+$/', $segment) === 1
      && preg_match('/[a-z]/', $segment) === 1
      && preg_match('/[A-Z]/', $segment) === 1
      && preg_match('/\d/', $segment) === 1;
  }

  /**
   * Redacts the context values inside a cache ID.
   *
   * @param string $cid
   *   The cache ID.
   *
   * @return string
   *   The cache ID with sensitive values replaced by a short hash.
   */
  public function redact(string $cid): string {
    if (!$this->enabled || $cid === '') {
      return $cid;
    }

    // The internal page cache uses the request URL itself as the cache ID, so
    // whatever a visitor put in the query string is the identifier. That can
    // be a password reset token, an email address or a session hint, and it
    // would otherwise be written to the report verbatim.
    $cid = $this->redactQueryString($cid);

    if (!str_contains($cid, ']=')) {
      return $cid;
    }

    // A context value ends where the next context begins, not at the first
    // colon. Stopping at the colon left the most dangerous context of all
    // almost entirely in the clear: the url context is the full request URI,
    // so "[url]=https://example.com/user/reset/1/…/TOKEN" hashed the word
    // "https" and wrote the rest, token included, straight to the report.
    //
    // The lookahead deliberately absorbs anything after a colon that is not
    // the start of another context, so a value that happens to contain one is
    // hashed whole. That over-redacts rather than under-redacts, which is the
    // right way round for this class.
    return (string) preg_replace_callback(
      '/\[([^\]]+)\]=(.*?)(?=:\[|$)/s',
      function (array $matches): string {
        $token = $matches[1];
        if (!$this->isSensitive($token)) {
          return $matches[0];
        }
        if ($matches[2] === '') {
          return $matches[0];
        }
        return sprintf('[%s]=#%s', $token, substr(hash('xxh3', $matches[2]), 0, 8));
      },
      $cid,
    );
  }

  /**
   * Replaces the values of query parameters while keeping their names.
   *
   * The names are what a fragmentation report needs: knowing that a page
   * varies by "utm_source" is the finding. The values are what leaks.
   *
   * @param string $cid
   *   The cache ID, which may be or contain a URL.
   *
   * @return string
   *   The cache ID with query values replaced by a short hash.
   */
  private function redactQueryString(string $cid): string {
    $position = strpos($cid, '?');
    if ($position === FALSE) {
      return $cid;
    }

    $head = substr($cid, 0, $position + 1);
    $query = substr($cid, $position + 1);

    // A cache ID can carry a query string and then keep going with context
    // keys. Without bounding the query at the first of those, one greedy match
    // swallows the whole tail and the report loses the context names it exists
    // to show.
    $tail = '';
    $boundary = strpos($query, ':[');
    if ($boundary !== FALSE) {
      $tail = substr($query, $boundary);
      $query = substr($query, 0, $boundary);
    }

    $redacted = preg_replace_callback(
      '/([^=&]+)=([^&]*)/',
      static fn (array $m): string => $m[2] === ''
        ? $m[0]
        : sprintf('%s=#%s', $m[1], substr(hash('xxh3', $m[2]), 0, 8)),
      $query,
    );

    return $head . ($redacted ?? $query) . $tail;
  }

  /**
   * Decides whether a context token's value must be hidden.
   *
   * @param string $token
   *   The cache context token, possibly parameterised.
   *
   * @return bool
   *   TRUE when the value must not be displayed.
   */
  private function isSensitive(string $token): bool {
    foreach ([...self::SENSITIVE, ...$this->extraTokens] as $prefix) {
      if ($token === $prefix || str_starts_with($token, $prefix . ':')) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
