# Cache Lens

Measures how many round trips a request makes to the cache, which bins and
tiers are involved, and audits the cache configuration for costly
misconfigurations.

## Table of contents

- Introduction
- Requirements
- Recommended modules
- Installation
- Configuration
- Usage
  - The sample list
  - One page across many samples
  - Reading one request
  - Two-tier bins
  - Profiling a single request
  - Checking the numbers against the server
  - Exporting the measurements
  - From the command line
- How it works
- Known limitations
- Security and privacy
- Troubleshooting
- FAQ
- Maintainers

## Introduction

Cache Lens answers four questions about one real request:

- **How many times did it leave the PHP process to talk to the cache?**
- **Which bins was that traffic for?** Per bin: reads, writes, hit rate, round
  trips, network time and in-process time.
- **Which tier served it?** L1 (APCu, inside the container), L2 (Redis,
  Memcache, across the network) or the site database.
- **How much of the request's wall time went into the cache?** The sample
  records total wall time, the time spent inside cache backend calls split into
  network time and in-process time, CPU time and the remainder that was
  something other than cache.

The headline figure is **round trips**, not cache operations. One
`getMultiple()` of forty cache IDs can cost one trip, forty-two, or none at
all, depending entirely on which backend is in front of it, so counting
operations answers the wrong question. *How it works* sets out how each backend is
classified, which per-operation behaviour has been verified rather than
assumed, and what the module does when it meets a backend it has never heard
of.

Every sample carries a **verdict**: one sentence saying whether this request is
healthy, what the evidence is, and what to do next. The rules and the
thresholds behind it are written down under *How it works*, because a
diagnostic tool that will not show its workings cannot be trusted.

Separately, and without any sampling, Cache Lens audits how the cache is wired
and reports what that wiring costs: whether cache tag checksums go to the
database while the bins are on Redis, whether the Redis module has silently
fallen back to Predis, whether Redis connections are persistent, how payload
compression is really configured — including compression the client is doing
that the redis module knows nothing about — whether chained bins actually have
a fast tier to chain over, whether the trip counts are being verified against
the server, and whether sampling is on at all. Several of the answers are one
line in `settings.php`.

- Project page: <https://www.drupal.org/project/cache_lens>
- Issue queue: <https://www.drupal.org/project/issues/cache_lens>

## Requirements

- Drupal 10.2 or later, or Drupal 11. Developed against 10.6.x and 11.4.x, and
  the test suite is run against both.
- PHP 8.3 or later. This is stricter than Drupal 10 itself, which allows 8.1,
  and it is declared in `cache_lens.info.yml` as well as in `composer.json` so
  that Drupal refuses to enable the module on an older PHP rather than failing
  somewhere less obvious. On Drupal 10 sites still on PHP 8.1 or 8.2, this is
  the constraint to raise in the issue queue.
- No other module is required.

Optional:

- APCu — used by default to store samples, and by core's `ChainedFastBackend`
  as the fast tier. Cache Lens works without it; see the `storage` setting.

## Recommended modules

Neither of these is required, and the module does not degrade without them: it
installs, samples and audits without them, and on a site whose bins are on the
database every figure is still derived from verified behaviour. What they add
is the Redis specific audit checks, verification of the trip counts against the
server, and verified per-operation figures for backends core does not ship.

- **[Redis](https://www.drupal.org/project/redis)** (`drupal/redis`) — when
  present, the audit adds Redis specific checks (client library, persistent
  connections, compression). Its PhpRedis, Predis and Relay backends are in the
  verified per-operation table, so their round trips are derived rather than
  estimated, and the independent check described under *Checking the numbers
  against the server* works by asking the Redis server how many commands it
  really ran, so it needs this module's client.
- **[Memcache](https://www.drupal.org/project/memcache)** (`drupal/memcache`) —
  `MemcacheBackend` is in the verified per-operation table too, so its round
  trip figures come from what that backend actually does per operation rather
  than from the pessimistic one-trip-per-key fallback.

## Installation

```
composer require drupal/cache_lens
drush en cache_lens
```

Installing the module measures nothing on its own. Sampling is off until
`settings.php` says otherwise, which is deliberate: see *Configuration*.

Grant the permissions that matter to the people who need them. Both are marked
`restrict access`:

- **View Cache Lens reports** — read the samples and the audit.
- **Administer Cache Lens** — additionally discard stored samples and view the
  module status page.

## Configuration

All configuration lives in `settings.php`. There is no configuration form and
no configuration entity, and that is not laziness: bootstrap cache bins are
instantiated before the service container, the database and the configuration
system exist, so the sampling decision has to be answerable from `$settings`
and the raw environment alone. The page at
`/admin/config/development/cache-lens` is a read-only status page.

A complete example, showing every supported key with its default behaviour
described:

```php
$settings['cache_lens'] = [

  // Master switch. While this is FALSE or absent, no bin is wrapped, no
  // operation is recorded and no sample is written, whatever the other keys
  // say. Default: FALSE.
  'enabled' => TRUE,

  // How much traffic to measure. 1 samples every request, 50 samples one
  // request in fifty, 0 (or absent) samples nothing at all, which is the
  // useful setting together with 'token'. Default: 0.
  'sample_rate' => 50,

  // Only sample requests that carry a session cookie. The check looks for a
  // SESS or SSESS cookie by name, because the session subsystem has not
  // booted yet at the point the decision is taken. Default: FALSE.
  'only_authenticated' => FALSE,

  // When non-empty, only paths starting with one of these prefixes are
  // sampled. Default: no prefix filtering.
  'path_prefix' => ['/node', '/admin/content'],

  // Paths that are never sampled. Applied before 'path_prefix'. Cache Lens's
  // own report and settings pages are always excluded, so the module never
  // measures itself. Default: none.
  'exclude_paths' => ['/health', '/cron'],

  // Shared secret for profiling individual requests on demand. A request
  // carrying this value in the X-Cache-Lens header, or in a cookie named
  // cache_lens, is sampled regardless of sample rate, path filters, the
  // authentication filter and the CLI guard. Compared with hash_equals().
  // Default: no token.
  'token' => 'a-long-random-string',

  // Sample command line requests (Drush, cron run from the shell). Off by
  // default, because a Drush command is not the request you are usually
  // trying to explain. Default: FALSE.
  'cli' => FALSE,

  // Hard cap on the operations recorded in one request. On reaching it the
  // recorder stops collecting and the sample is flagged as truncated, so a
  // pathological request cannot grow the buffer without bound. A truncated
  // sample is always given the "Unreliable" verdict. Values below 100 are
  // raised to 100. Default: 5000.
  'max_operations' => 5000,

  // How many swallowed instrumentation failures are tolerated before
  // collection stops for the rest of the request. This is the circuit
  // breaker: a systematic failure must not become a systematic tax. Values
  // below 1 are raised to 1. Default: 25.
  'failure_threshold' => 25,

  // How many samples are kept before the oldest are discarded. Values below 1
  // are raised to 1. The interface and the JSON download read at most the 200
  // newest of them whatever this says; the Drush commands can go further with
  // --last. Default: 100.
  'samples' => 100,

  // How long one sample survives, in seconds. Applies to APCu storage only;
  // file storage prunes by count, not by age. Values below 60 are raised to
  // 60. Default: 3600.
  'sample_ttl' => 3600,

  // Where samples are kept: 'auto' prefers APCu and falls back to files when
  // it is unavailable, 'apcu' pins APCu with no fallback, 'file' pins files.
  // Default: 'auto'.
  'storage' => 'auto',

  // Directory used by file storage. Default: a per-site directory under the
  // system temporary path, named from a hash of the site's hash_salt.
  'storage_directory' => '/var/www/shared/cache-lens',

  // Replace cache context values and query string values inside stored cache
  // IDs with a short stable hash. On unless explicitly set to FALSE.
  // Default: TRUE.
  'redact' => TRUE,

  // Extra cache context tokens to redact, on top of the built-in list
  // (cookies, headers, session, ip, url and its variants, user.permissions,
  // private_temp_store). Default: none.
  'redact_contexts' => ['url.query_args:tracking_id'],

  // Ask the cache server how many commands it really executed, so the derived
  // trip counts have something independent to be checked against. Costs six
  // INFO commands on a sampled request that reaches a remote bin — two
  // readings of three commands each — and nothing on one that does not. On
  // unless explicitly set to FALSE. Default: TRUE.
  'verify' => TRUE,
];
```

The filters are applied in this order, and the first one that says no ends the
decision:

1. `enabled` must be true. Nothing else is even read otherwise.
2. Cache Lens's own pages are excluded unconditionally.
3. `token`, if configured and presented, sampling stops here with a yes.
4. `cli` — command line requests are dropped unless this is true.
5. `only_authenticated`.
6. `exclude_paths`.
7. `path_prefix`.
8. `sample_rate`.

Because the token is checked at step 3, it overrides everything below it. It
does not override `enabled`, and it does not make the module measure itself.

Sampling under Drush additionally needs APCu's `apc.enable_cli` if you want
`storage` to stay on APCu; otherwise the CLI process writes samples that the
web process cannot see. Use `'storage' => 'file'` for CLI profiling.

The status report (`/admin/reports/status`) shows whether sampling is on, the
effective rate, which storage is in use and whether it can be written to.

## Usage

| Path | What it is |
| --- | --- |
| `/admin/reports/cache-lens` | One row per sampled request: verdict, time, page, anonymous or signed in, cache time against wall time, round trips, hit rate. |
| `/admin/reports/cache-lens/page` | Every sampled request grouped by page, reported as medians. |
| `/admin/reports/cache-lens/sample/{sample}` | One request in full. |
| `/admin/reports/cache-lens/audit` | The cache configuration audit. Needs no sampling. |
| `/admin/reports/cache-lens/clear` | Discard every stored sample. |
| `/admin/reports/cache-lens/export` | Every sample as a self-describing JSON document. Add `?detail=full` for the per-call list. |
| `/admin/reports/cache-lens/sample/{sample}/export` | One request as JSON, with every call it made. |
| `/admin/config/development/cache-lens` | Read-only status of the instrumentation. |

### The sample list

One row per sampled request, newest first, each with its verdict chip. Above
the table is a one-line summary of every stored page sample — aggregated CSS,
JS and favicons are left out, as described below — how many there are, across
how many pages, and the median request, so that any single row can be judged
against something.

The filter form submits over GET, so a filtered view can be bookmarked and
shared: filter by path fragment, by anonymous or authenticated, and by a
minimum number of round trips.

**Aggregated CSS and JS files and favicons are hidden by default**, and there
is an *Include CSS and JS files* checkbox to bring them back. They are genuine
samples: the first request for an aggregated asset is built by PHP and does
real cache work. But nobody arrives at this report to investigate a stylesheet,
and a dozen asset rows bury the pages that are worth reading. A sample counts
as an asset when its route is `system.css_asset` or `system.js_asset`, or its
path contains `/files/css/` or `/files/js/`, or it ends in `.ico`. Assets are
excluded from the medians and from the by-page view unconditionally, checkbox
or not.

### One page across many samples

`/admin/reports/cache-lens/page` groups every sample by route — falling back to
the path when a request matched no route — and reports, for each page, how many
samples there are and the **median** cache time, wall time, round trips and hit
rate, alongside the worst round trip count seen and a *slowest* link, which
opens the sample of that page that spent the most time in cache — usually not
the same request as the one with the most round trips. Add `?route=<name>` to
narrow it to one page, or `?path=<path>` for requests that matched no route;
the *See them all* link on a request detail sends whichever of the two applies.

This page exists because a single request is dominated by noise. On a real
measurement taken on an idle laptop, one page did half the cache work of the
previous request to the same URL and still took longer, because the machine was
busy elsewhere. A reader shown only the second row would have drawn a confident
and wrong conclusion. Three samples of a page is the minimum before Cache Lens
will compare anything against its history.

Medians rather than means throughout: one cold request after a deployment would
drag an average far enough to hide everything else.

### Reading one request

The detail page is built in three tiers, because what a first-time reader needs
is a verdict and three numbers, and what an experienced reader needs is
everything.

- **The verdict** — see *The verdict* under *How it works*.
- **Three headline numbers** — time in cache and what share of the page that
  was; round trips with the `remote` / `db` / `local` breakdown; and the share
  of reads that found data.
- **How this request compares** with the median of the same page, when there
  are at least three samples of it.
- **Where the time went** — a bar splitting wall time into time waiting on the
  network, time reading caches inside this process, and everything else; then
  the six most expensive bins.
- **Advanced detail**, collapsed: every bin with every column, the cost of
  cache tag validation, the page fragments looked up with their amplification
  and redirect steps, what the page varies by, and the individual operations in
  order with a client-side filter.

Some things worth knowing while reading it:

- **Hit rate** excludes cache redirects. A redirect is a signpost to another
  cache ID, not data, so counting it as a hit would inflate the hit ratio of
  exactly the bin under investigation.
- **Memory copies discarded** (`l1_stale`) counts entries that were found in
  the fast tier and then thrown away as older than the bin's last write,
  forcing the same cache ID to be fetched again from the consistent backend.
  That is not noise: it is precisely how often the fast tier was warm and
  useless.
- **Lookups and amplification** turn raw `get()` counts into logical render
  cache lookups and the number of sequential trips each one really cost.
  Amplification is averaged over the lookups that actually reached a backend,
  because many are served from a memory-backed variation cache at no cost and
  including them would make an expensive redirect chain look cheap.
- **Contexts** shows which cache contexts drove the most lookups, which is
  where render cache fragmentation shows up.
- **Checksums** is the cost of cache tag validation, measured and reported
  separately from the bins precisely because it happens inside them: the time
  is subtracted from the read that triggered it, so it is counted once rather
  than charged both to the tag row and to the bin. Its round trips are counted
  where they happen, which is what makes the total reconcile with what the
  server reports.
- **Wall, cache and unaccounted time** say how much of the request the cache
  actually explains. If cache time is 8 ms of a 900 ms request, the cache is
  not the problem, and that is a useful answer too.

Every sample is stamped with the core version.

### Two-tier bins

A bin behind core's own `ChainedFastBackend` is measured at three points: the
fast tier (L1), the consistent tier (L2), and the chain wrapper that the page
actually called. A **subclass** of it is measured as a single bin instead: to
split the tiers the module has to build a chained backend of its own, and doing
that to a subclass would hand the site an object it never asked for. Less
detail, and the site keeps running what it configured. Such a bin is reported
as an estimate, so its trip count carries the usual asterisk. That produces three views of the same logical operation, and mixing
them would count one read two or three times. So:

- **Reads, hits, writes and redirects for a two-tier bin are reported in the
  caller's terms** — what the page asked for and what it got back — taken from
  the chain wrapper alone, never as the sum of what the two tiers saw. The
  *Calls* column is the exception and says so: it counts backend calls, so it
  is legitimately larger than the number of things the page asked for.
- **Round trips still come from the tiers**, because the chain wrapper itself
  performs none: it is classified as a chain and contributes zero.
- **Time comes from the tiers only.** The chain wrapper's own duration already
  contains the time of the tiers underneath it, so counting it too would charge
  the same milliseconds twice. The consequence is that the per-bin time column
  sums to the headline cache time instead of overshooting it, and that network
  time plus in-process time is that same total, split. Every duration is
  measured in nanoseconds and rounded to one decimal only for display, so
  adding up the printed per-bin figures can land a tenth of a millisecond away
  from the printed total. That is the rounding, not a discrepancy: the totals
  are derived from the unrounded measurements.
- **Discarded fast tier entries are derived, not observed.** Whatever the chain
  handed back that the consistent tier did not supply must have come from the
  fast tier and survived; anything else the fast tier returned was thrown away
  as too old.

There is one further trip that belongs to neither side. `ChainedFastBackend`
keeps a last-write timestamp for the bin in the consistent backend and fetches
it the first time the bin is read in a request, to decide whether the fast tier
can be trusted at all. Cache Lens gives that read its own operation name
(*check for recent writes* in the operations table), counts it as the round trip
it really is, and excludes it from reads, hits and writes — it is
instrumentation of Drupal's own making rather than a read of site data, and
counting it as an L2 hit makes every two-tier bin look as though its fast tier
had been discarded.

It is worth knowing that this trip exists: **one unavoidable round trip per
two-tier bin per request**, before the page has asked for anything, plus one
more each time the bin is written and the stamp is refreshed. On a site with
several chained bins whose consistent tier is remote, that is a fixed floor no
amount of cache warming will remove, and that is a finding in itself.

### Profiling a single request

To measure one specific request without waiting for a sample rate to hit, and
without instrumenting anyone else's traffic:

```php
$settings['cache_lens'] = [
  'enabled' => TRUE,
  // Ordinary traffic is never sampled.
  'sample_rate' => 0,
  'token' => 'a-long-random-string',
];
```

Then make the request with the header:

```
curl -s -o /dev/null -H 'X-Cache-Lens: a-long-random-string' https://example.com/some/page
```

To profile a click-through as a logged-in user instead, set a cookie named
`cache_lens` to the same value in the browser; every request that carries it is
sampled. The value is compared with `hash_equals()`, so use a long random
string and treat it as a credential.

Open `/admin/reports/cache-lens`: the newest sample is the request just made.
The report pages themselves are never sampled, so browsing the results cannot
pollute them.

Load the page more than once. One sample is an anecdote, and the module will
say so until it has three of the same page.

### Checking the numbers against the server

Round trip figures in this module are *derived* wherever the backend allows it:
an operation plus a table of backend behaviour produce a number. Relay is the
exception, and *Relay is measured, not derived* explains why. A derivation is
only as good as its table, and a table can be wrong, out of date, or simply not
cover the backend in front of it.

So each sampled request also asks Redis how many commands it executed, and the
detail page shows both figures side by side under **Checked against Redis**.
That command count is read from the server rather than worked out from the
table, which is what makes it worth comparing against.

They are not quite the same unit and are not expected to match exactly: a
genuinely pipelined read is several commands in one trip, so commands sit a
little above trips on a backend that pipelines. They should nevertheless be
close, and a large gap is a finding rather than something to explain away — it
means traffic the module never saw at all. The bootstrap container cache is one
explanation and is invisible by design; a backend whose real behaviour differs
from the table under *Verified behaviour, and estimates* is the other, and that
one is a bug worth reporting.

The check issues six `INFO` commands per sampled request that reaches a remote
bin: two readings of three sections each — `commandstats`, `clients` and
`stats`. A sampled request that never touches a
remote cache costs nothing, because the opening reading is only taken when the
first remote backend is wrapped.

They are not subtracted from the result. `INFO` is dropped from the breakdown
entirely and the total is summed from the commands that remain, so the headline
figure and the breakdown it is summed from always agree. The table under it
lists the twelve busiest commands, so on a request that used more than twelve
it will not add up to the headline. The one consequence worth knowing: `INFO`
calls made by anything else are dropped too, which only matters in the
non-isolated case described below. Turn the check off with:

    $settings['cache_lens']['verify'] = FALSE;

On a Redis-backed site the two now line up closely. Measured over nine requests
on the development site, seven matched to the command and two differed by 0.7%. A gap that grows in proportion to the size of the request is not noise:
it means the table under *Verified behaviour, and estimates* has fallen behind
what the backend really does, and it is worth reporting on the issue queue.

**The isolation caveat.** Redis counts commands for the whole server, so the
difference between two readings includes anything else that talked to it while
the page was building. The sample records how many clients were connected and
labels the figure accordingly: with one client it is exact, with several it is
an upper bound. For an exact reading, profile against a Redis nobody else is
using.

**Bytes, as well as trips.** The same readings carry how much data crossed the
network, and that is the half of the cost a trip count cannot see. Trips say how
often the page waited; bytes say how much each wait carried. The distinction
matters the moment payload compression enters the picture, because compression
moves one and leaves the other untouched. Measured on the same page with the
same warm cache, turning on the client's LZ4 codec:

| | Trips | Commands | Bytes sent | Redis memory |
| --- | --- | --- | --- | --- |
| No compression | 33 | 38 | 462 KB | 5.06 MB |
| LZ4 in the client | 33 | 38 | **100 KB** | **2.37 MB** |

Identical trips, a fifth of the bytes, half the memory. Whether that is worth
the CPU depends entirely on where the cache is: beside the web server the times
were indistinguishable, and across an availability zone a fifth of the bytes is
a fifth of the transfer time. The report gives both figures so the question can
be answered rather than guessed.

### Exporting the measurements

The interesting questions about a cache are rarely about one request, and the
answers are rarely found by reading a table. So everything the module has
measured can be taken out as a single JSON document and handed to whatever is
better placed to look for the pattern: a script, a spreadsheet, a language
model.

**One file, with everything needed to interpret it.** The document carries the
samples, the medians per page, the module's verdict on each request, the
environment the measurements were taken in — which bin is served by which
backend, where cache tag checksums live, how the module itself is configured —
and the configuration audit. Most useful conclusions come from the combination
rather than from the numbers alone: "six hundred round trips" means one thing
when tag checksums are on Redis and quite another when they are in the database.

**It explains its own fields.** Roughly thirty of them, chosen because a wrong
guess about them leads to a wrong conclusion, together with the module's known
blind spots and a short list of questions worth asking of the data. This is not
padding. Whatever reads the file cannot read this repository, and a consumer
that has to guess what `l1_stale` means will guess wrong — plausibly, and
therefore expensively. `totals.local` counts *operations* and not round trips;
`verification.counted` covers only the trips that went to the cache server, so
it is smaller than `totals.round_trips` on any site that also caches in the
database; a `page_baseline` of `null` means too little history, not zero. Each
of those is a sentence in the file.

**Field names are English; the prose follows the interface.** Every field name,
identifier, level and severity in the document is English and stable, and those
are what a consumer should key on: `verdict.id` names the rule that fired,
`configuration_audit[].id` names the check. The sentences that go with them are
translated like the rest of the interface, and the document records which
language it came out in under `cache_lens.language`, so nothing has to be
guessed. Matching on the text of a headline will break the first time the site
is administered in another language.

**Two sizes.** The summary leaves out the per-operation list, which is by far
the largest part of a sample and almost never what a cross-request question
needs. On a real site fourteen samples came to **319 KB** summarised and
**4.9 MB** with every individual cache call included — the difference between a
file that fits comfortably in a language model's context and one that does not.
When the per-call detail is the point, export the single request instead: one
request with all of its calls came to **287 KB**.

- **From the report.** *Export everything as JSON* on the sample list, and
  *Export this request as JSON* on a request's detail page. Add `?detail=full`
  to the whole-set address for the per-call list.
- **From the command line:**

```bash
# The newest 200 samples, pretty printed to standard output.
drush cache-lens:export

# A smaller window, straight into a file.
drush cache-lens:export --last=20 --file=cache-lens.json

# Everything, including the per-call list (at most the first 1500 of a request).
drush cache-lens:export --full --file=cache-lens-full.json

# It composes, so the usual tools work.
drush cache-lens:export --last=50 | jq '.pages[] | {path, median_round_trips}'
```

The same storage caveat as `drush cache-lens:report` applies: a Drush run reads
the samples of the process it runs in, so with the default APCu storage it will
not see what the web server recorded. Use `file` storage on a shared path when
the export has to cover web traffic.

**Treat the file as diagnostic data about real traffic.** It contains cache IDs
and request paths, which is exactly what makes it useful and exactly what makes
it sensitive. It is subject to the same rules as the interface: cache IDs are
redacted before they are *stored*, so an export inherits that redaction, and
turning `redact` off puts cookie values, header values and query string values
into the export as well as onto the screen. Both export addresses are behind
`view cache lens reports`, the same permission as the report itself. Once the
file has been downloaded the site has no further say in where it goes, so send
it the way you would send a log: deliberately, and to somebody who should see
it.

### From the command line

Every command is provided by Drush, and each has a hyphenated alias
(`cache-lens-audit`, `cache-lens-report`, `cache-lens-clear`,
`cache-lens-export`) for anyone whose shell dislikes the colon.

`cache-lens:report` lists the 20 newest samples unless `--last` says otherwise;
`cache-lens:export` includes 200. `audit` and `report` accept Drush's `--format`
and `--filter`; `export` deliberately does not, because it emits one document
whose shape is the point and flattening it into rows would destroy exactly what
makes it readable.

`cache-lens:clear` empties every storage this site could be using, not only the
one the current process would have selected, and says so when APCu is
unreachable from the command line — which is the case where a Drush run and the
web server keep separate sets of samples.

```bash
# Run the configuration audit. Exits 1 when any finding is critical, so it can
# gate a deployment.
drush cache-lens:audit
drush cache-lens:audit --format=json

# List recent samples.
drush cache-lens:report --last=5
drush cache-lens:report --format=json

# Export the measurements as a self-describing JSON document, for reading
# somewhere else. See "Exporting the measurements".
drush cache-lens:export --last=20
drush cache-lens:export --full --file=cache-lens.json

# Discard everything stored.
drush cache-lens:clear
```

Samples are stored per process, so a Drush run and the web server only see the
same set when `storage` is `file` and both can reach `storage_directory`. With
the default APCu storage, `drush cache-lens:report` reports on the command line
process and will usually be empty.

## How it works

Measurement is done by decorating four core services: `cache_factory` (every
bin), `cache.backend.chainedfast` (to tell L1 from L2 inside a chained bin),
`variation_cache_factory` (to group a lookup with its redirect chain) and
`cache_tags.invalidator.checksum` (because tag validation happens *inside* the
cache read being timed and would otherwise be charged to the wrong backend).
Nothing in core is patched or subclassed; every wrapper is composition over an
interface, so it works with Redis, Memcache, the database, or a backend that
does not exist yet.

It also reports how a logical `VariationCache` lookup expands into a chain of
sequential backend reads, so a render cache lookup is shown as one lookup
costing *n* round trips rather than as *n* unrelated `get()` calls.

### Round trips, not operations

Counting cache operations answers the wrong question.

A `getMultiple()` of forty cache IDs is:

- **one** pipelined round trip against Predis or Memcache;
- **forty-two** against phpredis, which wraps the same forty reads in a
  transaction rather than a pipeline, and pays for the `MULTI` and the `EXEC`
  as well;
- **forty** against the redis module's Relay client, which groups nothing at
  all — though for Relay that figure is only the fallback, because its reads are
  measured rather than derived; see *Relay is measured, not derived*;
- **zero** against APCu, which lives in this process's shared memory.

Counting operations makes all four look identical. Cache Lens classifies each
backend as local, remote, database or unknown, and converts every operation
into the number of times the process actually had to leave.

#### The headline figure and the three numbers under it

The headline is **round trips**: how many times this request left the PHP
process for the cache. Three figures sit under it, and they are not three
slices of one pie:

- **`remote`** — round trips that crossed the network to a cache server. Trips
  made by a backend Cache Lens does not recognise are counted here too, because
  the pessimistic reading of an unknown backend is that it is remote.
- **`db`** — round trips that went to the site database.
- **`local`** — a count of **operations**, not of trips. These are calls that
  were answered inside this process, by APCu, by an opcached PHP file or by a
  null backend, and they contribute **zero** round trips. Memory bins are never
  instrumented at all — see *Known limitations* — so their calls do not appear
  here either.

So `remote + db` accounts for every round trip in the headline, exactly.
`local` is reported alongside them so that a bin served entirely from shared
memory does not look idle, but adding it to the other two produces a number
that means nothing.

### Verified behaviour, and estimates

Assuming that "a multi operation is one trip" would be wrong in both directions
and by large factors, so Cache Lens does not assume it. It holds a table of
**verified** per-operation behaviour, read out of the backend source rather
than inferred from a namespace, covering the redis module's PhpRedis, Predis
and Relay clients, the memcache module, and core's database and in-process
backends:

| Backend | `getMultiple()` | `set()` | `setMultiple()` | `deleteMultiple()` | `invalidateMultiple()` |
| --- | --- | --- | --- | --- | --- |
| `Drupal\redis\Cache\PhpRedis` | **1 per key, +2** | **4 trips** | **4 per item** | 1 trip | 1 per item |
| `Drupal\redis\Cache\Predis` | 1 trip | 1 trip | 1 per item | 1 trip | 1 per item |
| `Drupal\redis\Cache\Relay` | **measured** | **4 trips** | **4 per item** | 1 trip | 1 per item |
| `Drupal\memcache\MemcacheBackend` | 1 trip | 1 trip | 1 per item | 1 per key | 1 per item |
| `Drupal\Core\Cache\DatabaseBackend` | 1 query | 1 query | 1 per 100 items | 1 per 1000 keys | 1 per 1000 keys |
| `ApcuBackend`, `PhpBackend`, `MemoryBackend`, `NullBackend` | 0 | 0 | 0 | 0 | 0 |

**Every redis client also pays one trip per bin per request** the first time a
read brings anything back: the backend checks whether the entry predates the
last time the bin was emptied, and that check fetches a stamp from the server
once and then remembers it. It is small, it is systematic, and it was the whole
of what the verification block used to report as unexplained — on a measured
page, eight unaccounted commands and exactly eight bins that had returned data.

A single-key read costs one trip on every recognised remote backend, because
each of them skips its grouping machinery when there is only one key to fetch.
The database chunk sizes are the ones core actually uses, and they are not
symmetric: a read of any width is one `cid IN ()` statement, deletions and
invalidations chunk at a thousand cache IDs, and the write chunk is
`DatabaseBackend::MAX_ITEMS_PER_CACHE_SET`, which is a hundred. The contrib rows were checked
against redis 8.x-1.11 and memcache 8.x-2.5, and the module's own unit tests
pin them, so if a contrib release changes the behaviour the table becomes
wrong rather than quietly approximate.

This matters because the differences are not small, and the largest of them is
the one that reads like a detail. **A `MULTI` is not a pipeline.** The redis
module groups its commands with the client's `multi()` call, which in phpredis
opens a transaction: every queued command is written to the socket on its own
and waits for the server to answer `+QUEUED`, so the group costs a round trip
per command plus one each for `MULTI` and `EXEC`. Only `multi(Redis::PIPELINE)`
sends them together, and the redis module never asks for it. Measured against a
local Redis with 2000 keys:

| How the 2000 reads were issued | Time |
| --- | --- |
| 2000 separate `hGetAll` calls | 31.7 ms |
| the same calls inside a `MULTI` | 25.2 ms |
| the same calls inside a real `PIPELINE` | 1.3 ms |

A transaction costs what 2000 separate calls cost, not what one call costs.
The consequence for a write is larger still: `PhpRedis::set()` issues `MULTI`,
`HMSET`, `EXPIRE` and `EXEC` for a single cache entry, so one entry written is
four round trips, and a page saving a hundred render cache entries leaves the
process **four hundred times**.

Predis is the exception, and it runs the opposite way to the usual advice: it
is the one client of the three whose backend uses a genuine pipeline, for reads
and for writes alike. It costs more CPU per command and fewer round trips. On a
cache in the same machine the CPU dominates; when the cache is a network hop
away, and more so across availability zones, the round trips do.

### Relay is measured, not derived

Relay is the one client whose reads cannot be predicted by any table. It keeps
a copy of the data in this process's shared memory, refreshed by Redis' own
invalidation messages, so whether a read leaves the process depends on what
happened to be cached at that instant. Measured against a local Redis, reading
500 freshly written keys one at a time: the first pass cost **500 commands** on
the server, the second cost **zero**. A derived figure reports 500 both times
and overstates the second by all of it; on a real page the error reached 36%.

So for Relay the module asks the extension. Its counters record one miss per
command it could not answer locally, which is exactly the event this module
calls a round trip, and reading them costs about a microsecond. When the
counters cannot be read at all — no client has been built yet, or a Relay build
that does not report them — the module falls back to the derived figure of one
trip per key and says nothing, because an upper bound is better than a blank.
Two further limits, both measured rather than assumed:

- **Only reads are measured.** Relay records nothing for commands issued inside
  a transaction — a hundred consecutive `MULTI` blocks moved the counter by
  zero — and the redis module writes inside one. Writes therefore keep the
  derived figure of four trips per entry, which was itself confirmed by
  measurement: 200 writes produced exactly 800 commands.
- **Cache tag validation is still derived**, because the checksum provider is
  not a cache bin and does not pass through the instrumented backend.

Which bins Relay keeps in memory is a setting, `redis_relay_memory_bins`, and
the configuration audit reports it: on a cache a network hop away it is one of
the most valuable lines in `settings.php`, and it is invisible otherwise.

Reading a transaction as one trip is exactly the mistake this table exists to
prevent, and an earlier version of this module made it. On a real page it
reported 335 round trips where Redis had executed 820 commands, and it
explained the gap away as a difference of units. It is not: with the table
above the same page reports 2458 trips against 2500 commands executed.

**Anything not in that table is counted pessimistically: one round trip per
key.** That is the worst case, not a measurement, and Cache Lens says so rather
than pretending to know:

- the round trip figure is printed with an asterisk (`1,204*`) in the sample
  list, on the headline card and in the six-row bin table of a request. The
  full bin table under *Advanced detail* prints the figure without it;
- the bin's note column reads *estimated*;
- the sample's verdict is downgraded to **Unreliable** and names the class it
  did not recognise, so you can tell whether the estimate is worth trusting.

Everything except the trip counts — reads, writes, hit rates, timings — is
still measured directly and remains accurate for an unknown backend.

#### One level up: logical lookups

The same reasoning applies to render caching. A render cache lookup is not one
operation: `VariationCache` follows a chain of cache redirects, and the address
of each step depends on the answer to the previous one, so the steps are
strictly sequential. The report groups the backend operations of one logical
lookup and shows the amplification, which is the difference between "289 gets"
and "94 lookups costing 289 round trips".

### The verdict

Every sample is given a verdict: a level, a one-sentence headline, the evidence
and, where there is one, the thing to do next. It appears as a chip in the
sample list and as a banner at the top of the request detail.

The levels are:

| Level | Meaning |
| --- | --- |
| **Needs attention** | Something is costing real time and there is a known thing to do about it. |
| **Worth a look** | Worth understanding, but not necessarily a problem. |
| **Context** | Context the reader needs before drawing any conclusion from the figures. |
| **Unreliable** | The sample cannot be trusted, or part of it is a guess. |
| **Healthy** | Nothing stands out. |

The rules are evaluated in the order below and the first match wins. The order
encodes what a reader needs to hear first: whether the sample can be trusted at
all, then whether the cache is genuinely costing time, then the things worth
understanding — and within that, the ones that name something to go and fix
before the ones that only describe. "Heavy" is last of the real rules for
exactly that reason: on four measured pages that came back heavy, the wasted
fast tier rule matched too, and it is the one that says what to do.

| # | Rule | Level | Fires when |
| --- | --- | --- | --- |
| 1 | Incomplete sample | Unreliable | The recorder was truncated, **or** any instrumentation failure was swallowed, **or** fewer than 5 operations were recorded. |
| 2 | Estimated figures | Unreliable | Any bin in the request is served by a backend not in the verified table. Names the class. |
| 3 | Slow | Needs attention | Cache time ≥ 100 ms, **or** cache time ≥ 40 ms *and* ≥ 35% of wall time. |
| 4 | Tag checks on the database | Needs attention | ≥ 10 tag validations left the process, the checksum provider is `DatabaseCacheTagsChecksum`, and at least one bin is remote. Links to the audit. |
| 5 | Filling, not reading | Context | ≥ 25 entries written *and* the hit rate is below 40% (or there were no reads at all, so there is no hit rate). |
| 6 | Outlier | Worth a look | Round trips ≥ 2× the median for this page. Needs ≥ 3 samples of the same page. |
| 7 | Fast tier wasted | Worth a look | ≥ 50 fast-tier entries discarded, *and* ≥ 20 entries found in the fast tier, *and* the discarded ones are ≥ 40% of those found. |
| 8 | Redirect chains | Worth a look | ≥ 3 read trips per lookup on average, over ≥ 20 lookups that reached a backend. |
| 9 | Heavy | Worth a look | ≥ 600 round trips. Last of the real rules, because it names nothing to fix. |
| — | Nothing matched | Healthy | — |

Two kinds of threshold are used here, deliberately.

**Absolute thresholds** — every rule above except number 6 — answer the first
request on a site with no history at all. They are set conservatively so they
fire on things that are wrong on any site rather than on things that merely
look large. Rule 7 is the clearest example of why: an earlier version fired on
the absolute count alone, seven of twelve samples came back flagged, and a
verdict that fires on everything is wallpaper. It now needs the share as well.

**Relative thresholds** — rule 6 — compare a request against the median of
previous samples of the same page, which is the only way to say whether a
number is normal for this particular site. It needs at least three samples of
that page before it will say anything, so it is only evaluated where that
history is loaded: the request detail page and the JSON export. The sample list
computes its chips without a baseline, and therefore never shows this verdict.

## Known limitations

These are real. None of them is a bug that a future release quietly fixes.

### Pages served by the internal page cache are not sampled

An anonymous request answered from the internal page cache (`X-Drupal-Cache:
HIT`) is returned before Drupal builds a response, so there is nothing for the
module to record and no sample is stored. This is deliberate: the fast path
stays untouched, and a report full of one-operation samples would bury the
requests worth looking at.

To measure the same page as a page cache miss, add a unique query string:

    curl -s -o /dev/null "https://example.com/?cachelens=$(date +%s)"

Authenticated requests are unaffected, because the internal page cache never
serves them.

**Redis traffic that is not a cache operation is never measured.** The redis
module can also serve the `lock` and `flood` services, and its
`example.services.yml` does exactly that. Those are not cache bins, so their
commands never pass through the instrumentation: they are real traffic to the
same server that no sample can show. On a page that submits a form or acquires
a lock this is the usual reason the *Checked against Redis* block reports a
gap — measured at 43 commands on an authenticated form page whose cache work
otherwise reconciled exactly.

**The bootstrap container cache is never measured.** `cache.container` is read,
and on a cold container written, before the service container exists, which
means before the decorators that do the measuring exist. On a site that puts
the container cache on Redis this is a genuine round trip — often with a large
payload — that no sample can show. If you are chasing the last few milliseconds
of a request, measure that one separately.

**Bins that bypass `cache_factory` are not measured.** Instrumentation is
attached by decorating `cache_factory` and `cache.backend.chainedfast`. A bin
registered directly as a service with a `cache.bin` tag and its own class or
factory never passes through them, so its traffic is invisible to the sample.
The audit's bin inventory reads the `cache_bins` container parameter, so such
bins are still listed there and the gap is visible. Memory bins
(`MemoryBackend`, `MemoryCacheInterface`) are also left unwrapped on purpose:
they perform no round trips, and on Drupal 11 `cache.memory` is type hinted as
`MemoryCacheInterface` by entity storage, so handing back a plain wrapper would
be a fatal error at container build time.

**Round trips for an unrecognised backend are a worst case, not a
measurement.** See *Verified behaviour, and estimates*. The figure is marked
with an asterisk and the verdict says so, but if you run a cache backend Cache
Lens has never heard of, its trip counts are an upper bound and nothing more.

**APCu sample storage is per container.** Samples stored in APCu belong to the
container that recorded them. Behind a load balancer, or with several PHP-FPM
containers, the interface only shows the samples of whichever container served
the admin request, so a request you know was sampled can simply be missing.
There are two workarounds: set `'storage' => 'file'` with a
`storage_directory` on a volume shared by every container, or run a single task
for the duration of the profiling session. Samples are deliberately never
written to Redis, which would mean measuring Redis with Redis, nor to the site
database, which would both contaminate the measurement and grow a production
table.

**Enabling the module without the settings entry is inert, but not identical to
being uninstalled.** With no `$settings['cache_lens']` entry the sampler
answers no, every factory hands back the real backend unwrapped, and no
operation is recorded. It is not, however, byte-identical to having the module
uninstalled. The decorator definitions are compiled into the container, so
every call through `cache_factory`, `variation_cache_factory` and the chained
fast backend factory passes through one extra object and one extra virtual
call, plus one memoised sampling check. The cache tag checksum decorator is not
sampling gated at all: on every checksum validation it takes two `hrtime()`
readings, walks the tag list and calls a no-op recorder. That cost is small and
constant, but it is not zero, and this README will not claim parity it cannot
demonstrate. If you need parity, uninstall the module.

**Drupal 10 and Drupal 11 produce genuinely different numbers for the same
workload.** Drupal 11 changed the machinery being measured:

- `ChainedFastBackend` was rewritten. `set()` and `setMultiple()` no longer
  write through to the fast tier at all — the fast tier is now populated from
  `get()` instead. The last-write timestamp is stamped a full second into the
  future, and while it is in the future the fast tier is neither read nor
  written. So on Drupal 11 a request that writes to a chained bin and then
  reads it will legitimately show zero L1 reads, where the same request on
  Drupal 10 shows an L1 read that is then discarded: Drupal 10 does write the
  item to the fast tier, but only after stamping the timestamp a millisecond
  ahead, so the entry is born older than the stamp and counts as `l1_stale`
  rather than as a hit. Every sample records the core version it was taken
  on so you can tell which behaviour you are looking at, but the report does
  not adjust any figure for it.
- `VariationCacheInterface::getMultiple()` was added, and `RenderCache` batches
  its lookups, so a page whose render cache lookups were sequential on Drupal
  10 arrives in far fewer, larger calls on Drupal 11. The module records one
  lookup per fragment of a batch rather than one per batch, so the lookup count
  stays comparable and amplification keeps meaning "trips per fragment" — but
  the cost of the batch is shared between its members, so an individual
  fragment reads cheaper on 11 than the same fragment on 10.
- Cache tag preloading (`CacheTagsChecksumPreloadInterface`) lets a backend
  hand every tag it just read to the checksum provider in one go, so tag
  validation batches instead of trickling out one validation at a time.

Numbers are therefore not comparable across a major version. Every sample is
stamped with `\Drupal::VERSION` for exactly this reason: compare like with
like, or you will attribute a core change to your own.

**Durations are measured in PHP.** Each operation is timed with `hrtime()`
around the call into the real backend. That includes serialisation, the client
library and the network, and cannot separate them; it does not include the
recorder's own work, which sits outside the timed region. The split between
network time and in-process time is drawn from the backend's classification,
not from the wire: everything that left the process is network time, which
includes the site database, and only backends that live in this process count
as in-process. Wall time for the request is taken from `REQUEST_TIME_FLOAT` up
to the moment the sample is closed, after the response has been sent.

**The detail view is bounded.** `max_operations` caps what is recorded in a
request, and at most the first 1500 individual operations are kept in the
stored sample for the operations table. Totals are computed from everything
recorded, not from that truncated list.

## Security and privacy

**Cache IDs contain request data.** Cache context values end up verbatim inside
cache IDs. The `cookies:<name>` context puts the cookie value there, `headers`
can put an `Authorization` value there, and `url.query_args` puts whatever the
visitor typed in the address bar. A diagnostics page that displayed them
unmodified would be a disclosure vector.

Because of that:

- **Redaction is on by default.** With `redact` at its default, the values of
  the `cookies`, `headers`, `session`, `ip`, `url` (and `url.path`,
  `url.site`, `url.query_args`), `user.permissions` and `private_temp_store`
  contexts are replaced by a short stable hash before the sample is *stored* —
  not merely before it is displayed. The fragmentation report only needs to
  tell values apart, never to read them. Add site specific tokens with
  `redact_contexts`. Turning redaction off is a deliberate choice for a
  development environment.
- **Query string values inside cache IDs are redacted too.** The internal page
  cache uses the request URL itself as its cache ID, so whatever a visitor put
  in the query string *is* the identifier, and it would otherwise be written to
  the report verbatim — a password reset token, an email address, a session
  hint. Everything after the first `?` in a cache ID has its parameter values
  replaced by a short hash. The parameter **names** are kept, because knowing
  that a page varies by `utm_source` is the finding; the values are what leaks.
- **Credentials inside the request path are redacted as well.** A cache ID is
  not the only place a secret arrives. Core builds one-time login links of the
  form `/user/reset/1/1786262817/<hash>/login`, where the path *is* the
  credential, and a sample of that request would otherwise put a working login
  link on the report. Under the same `redact` setting, the tail of core's
  one-time link routes is replaced by a short stable hash, as is any path
  segment long enough and mixed enough — letters of both cases together with
  digits, twenty characters or more — to be a generated token rather than a
  name. Ordinary paths and URL aliases are left alone, because a reader
  recognises a page by its path.
- **Both permissions are restricted.** `view cache lens reports` exposes
  diagnostic detail about traffic served to real users; `administer cache lens`
  additionally allows discarding samples.
- **The stored sample keeps the request path, route, method, HTTP status and
  user ID.** The query string is deliberately not kept, and the path is
  redacted as described above.
- **Samples are stored outside the site's own caches**, in APCu or as JSON
  files. If you set `storage_directory`, put it somewhere the web server does
  not serve. Uninstalling the module discards the stored samples.
- **The profiling token is a credential.** Anyone who has it can cause their
  own requests to be instrumented. Use a long random value and change it when
  it has served its purpose.

Sampling has a cost on the requests it samples. `sample_rate` is a divisor, so a
**higher** number measures less: 500 samples one request in five hundred, while
1 measures every one of them. On a production site, prefer a high
`sample_rate`, or a token with `sample_rate` at 0, over measuring everything.

## Troubleshooting

### No samples appear at all, even after reloading a page

An anonymous request with no query string is answered by the internal page
cache before Drupal builds anything, so there is nothing to record and no
sample is written. That is the usual explanation, and it is by design rather
than a fault.

Load the page with a unique query string — `/?cachelens=1`, then
`/?cachelens=2` — or browse the site signed in, because the internal page cache
never serves an authenticated request.

The report rules out the other explanations for you. With nothing stored,
`/admin/reports/cache-lens` checks, in this order, whether the storage is
usable in this process, whether `enabled` is set, and whether anything is being
selected at all — a `sample_rate` of 0 with no `token` selects nothing — and it
only shows the two-address recipe above once all three have passed.

### Samples appear and then vanish

Three separate mechanisms discard samples, and all three are deliberate.

- **Storage is a ring buffer.** Only the newest `samples` are kept, 100 by
  default, and older ones are dropped as new requests are recorded. Raise
  `samples` when a profiling session needs a longer window — but note that the
  interface and the download read at most the **200** most recent samples
  whatever `samples` says, so a larger window is only visible through
  `drush cache-lens:report --last=N` and `drush cache-lens:export --last=N`.
  The medians per page are always computed over that same 200-sample window,
  whatever `--last` asks for, so the same page never shows one median on screen
  and another in the file.
- **APCu storage expires.** Under APCu a sample lives for `sample_ttl` seconds,
  3600 by default. File storage prunes by count only, never by age.
- **APCu storage is per container.** Every PHP-FPM worker of one container
  shares the same APCu segment, so workers are not the problem; separate
  containers are. Behind a load balancer, or with several PHP-FPM containers,
  the report shows only what the container serving the admin request recorded —
  so a sample you know was taken can simply be missing. Set
  `'storage' => 'file'` with a `storage_directory` on a path every container
  can reach, or profile against a single container for the length of the
  session.

### `drush cache-lens:report` is empty while the browser shows samples

The same cause, one step further out: a Drush run is a different process from
the web server, so with the default APCu storage neither can see what the other
recorded. Share them through the file system:

    $settings['cache_lens']['storage'] = 'file';
    $settings['cache_lens']['storage_directory'] = '/var/www/shared/cache-lens';

Sampling the Drush run *itself* is a separate switch and additionally needs
`'cli' => TRUE`; keeping `storage` on APCu for a CLI run additionally needs
APCu's `apc.enable_cli`, and still leaves the two sets of samples apart.

### The round trip figures carry an asterisk

At least one bin in that request is served by a backend that is not in the
verified per-operation table, so its trips could not be derived and were
counted pessimistically: one round trip per key. The asterisk marks a worst
case, not a measurement.

The sample's verdict names the class that was not recognised, which is what
tells you whether the estimate is worth anything — a backend that pipelines
will be reported at many times its real cost. Everything else in the sample,
reads and writes and hit rates and timings, is still measured directly and
remains accurate. See *Verified behaviour, and estimates*.

### The verdict says the sample is unreliable

Four different conditions produce that verdict:

- **The recorder was truncated.** The request reached `max_operations` and
  stopped collecting, so everything after that point is missing. Raise
  `max_operations` and take another sample.
- **Fewer than five operations were recorded.** Too little to describe a page.
  Usually the request profiled was a redirect, a 404 or an asset rather than
  the page you meant to measure.
- **Instrumentation failures were swallowed.** At least one failure inside the
  module was caught and discarded, so something went unrecorded. Enough of them
  additionally trip the circuit breaker at `failure_threshold`, after which
  collection stops for the rest of the request.
- **The figures are estimated.** An unrecognised backend, as above.

The first three say the sample is incomplete; the fourth says it is complete
but part of it is a guess.

### Everything is in English on a translated site

Every interface string is translatable, but the module ships no `.po` file of
its own: translations of a contributed project are collected and served by
[localize.drupal.org](https://localize.drupal.org), which is where a site gets
them from. Enable core's Interface Translation module and add the language, and
whatever has been translated on the localisation server is downloaded on the
next update check, or immediately from *Administration › Reports › Available
translation updates*.

Until a string has been translated there, it stays in English. Anything you
translate locally, or import from a `.po` file of your own, is kept: an imported
customised translation is not overwritten by a later download.

In the JSON export, field names and identifiers are always English and stable
while the prose follows the interface language; the document records which one
under `cache_lens.language`. See *Exporting the measurements*.

### The audit says cache tag validation goes to the database

**Why.** Drupal labels cache entries with tags so it can discard them in
groups, and it keeps a record of which labels are still valid. That record is a
separate service from the cache bins, and `$settings['cache']` does not cover
it. So a site can move every bin to Redis and leave the record in the database
without noticing: the check then runs inside the cache read being timed, and
its cost is charged to whichever bin triggered it.

**What to do.** With the redis module, add its services file to
`settings.php`:

    $settings['container_yamls'][] = 'modules/contrib/redis/example.services.yml';

That file also moves `lock` and `flood` to Redis. If you want only the checksum
provider, copy this block into a YAML of your own and reference that instead:

```yaml
services:
  cache_tags.invalidator.checksum:
    class: Drupal\redis\Cache\RedisCacheTagsChecksum
    arguments: ['@redis.factory']
    tags:
      - { name: cache_tags_invalidator }
```

Rebuild the cache and re-run the audit; the finding should turn green. The
"Checking what is still valid" block on a request detail shows what the change
bought: how many validations were performed and how many of them left the
process.

### Nothing is measured at all after enabling the module

That is the designed behaviour, not a failure. With no `$settings['cache_lens']`
entry the sampler answers no before reading anything else, every factory hands
back the real backend unwrapped, and no operation is recorded. Installing the
module turns nothing on; `settings.php` does — see *Configuration*.

Two pages will tell you what the module thinks its own state is:
`/admin/config/development/cache-lens`, and the Cache Lens rows on
`/admin/reports/status`, which report whether sampling is on, the effective
rate, which storage is in use and whether it can be written to. The
configuration audit at `/admin/reports/cache-lens/audit` needs no sampling and
works from the moment the module is installed.

## FAQ

**Is it safe to install on production?**

Installing it changes nothing on its own: sampling is off until `settings.php`
turns it on, and while it is off every factory hands back the real cache backend
unwrapped. Once it is on, only the sampled requests pay for the measurement. On
production, prefer a high `sample_rate` — it is a divisor, so 500 samples one
request in five hundred — or a `token` with `sample_rate` at 0 so that only your
own requests are measured. *Known limitations* is honest about the small
residual cost of having the module installed at all.

**Can a failure inside Cache Lens break a page?**

That is the one thing the design refuses to allow. Every wrapper runs the real
cache operation first and records afterwards, and every recording is wrapped so
that an exception inside the module is swallowed rather than returned to the
caller. Repeated failures trip a circuit breaker at `failure_threshold` and
collection stops for the rest of the request; the sample is then marked
**Unreliable**, because a partial measurement that looks complete is worse than
no measurement.

**Why is there no configuration form?**

Because the decision has to be answerable before there is anything to read
configuration with. Bootstrap cache bins are built while the service container
is still being assembled, before the database and the configuration system
exist, so sampling is driven from `$settings` and the raw environment alone. The
page at `/admin/config/development/cache-lens` reports the state; it does not
set it.

**Does it store anything in the site's cache or database?**

No. Samples go to APCu or to JSON files. Writing them to Redis would mean
measuring Redis with Redis, and writing them to the database would both
contaminate the measurement and grow a production table.

**Why does the same page report different numbers on Drupal 10 and Drupal 11?**

Because core changed the machinery being measured — `ChainedFastBackend` was
rewritten, `VariationCache` learned to batch, and cache tag preloading arrived.
The differences are real rather than an artefact of the module. Every sample is
stamped with the core version for exactly this reason; see *Known limitations*.

**Why is a bin I know is remote showing round trips I cannot account for?**

Compare the sample's *Checked against Redis* block with the trip count. If the
two are close, the numbers are sound. If the server reports far more commands
than trips were counted, either the traffic was never measured — the container
cache built during start-up is the usual case — or a backend is behaving
differently from the table in *Verified behaviour, and estimates*, which is a
bug worth reporting on the issue queue.

## Maintainers

The current maintainers are listed on the project page:
<https://www.drupal.org/project/cache_lens>
