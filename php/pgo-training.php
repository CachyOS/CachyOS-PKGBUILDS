<?php
// PGO training workload for the CachyOS php package.
//
// Simulates what real PHP applications spend time on: routing, a small DI
// container with attribute reflection, entities/enums/readonly objects,
// collections, templating through include + output buffering, escaping,
// validation, JSON/serialize, dates, XML/HTML parsing, CSV streams, hashing,
// compression and encryption. Run it with and without OPcache/JIT so that the
// profile covers the interpreter, the compiler and the optimizer.
//
// Usage: php -n pgo-training.php [scale]
declare(strict_types=1);

namespace PgoTraining;

use Attribute;
use ArrayAccess;
use Countable;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use JsonSerializable;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;
use Stringable;
use Traversable;

$scale = max(1, (int)($argv[1] ?? 1));
$sink = 0;

// --------------------------------------------------------------------------
// Domain model
// --------------------------------------------------------------------------

enum Status: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
            self::Archived => 'Archived',
        };
    }
}

#[Attribute(Attribute::TARGET_CLASS)]
final class Service
{
    public function __construct(public string $id = '', public bool $shared = true) {}
}

#[Attribute(Attribute::TARGET_METHOD)]
final class Route
{
    public function __construct(public string $method, public string $path) {}
}

trait HasTimestamps
{
    private ?DateTimeImmutable $createdAt = null;

    public function touch(DateTimeImmutable $now): void
    {
        $this->createdAt ??= $now;
    }

    public function createdAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }
}

interface Entity extends JsonSerializable
{
    public function id(): int;
}

final class Money implements Stringable
{
    public function __construct(public readonly int $cents, public readonly string $currency = 'EUR') {}

    public function add(Money $o): self
    {
        if ($o->currency !== $this->currency) {
            throw new InvalidArgumentException('currency mismatch');
        }
        return new self($this->cents + $o->cents, $this->currency);
    }

    public function multiply(float $f): self
    {
        return new self((int)round($this->cents * $f), $this->currency);
    }

    public function __toString(): string
    {
        return number_format($this->cents / 100, 2, ',', '.') . ' ' . $this->currency;
    }
}

final class Article implements Entity
{
    use HasTimestamps;

    private array $meta = [];

    public function __construct(
        private readonly int $id,
        public string $title,
        public string $body,
        public Status $status,
        public array $tags,
        public Money $price,
        public ?string $author = null,
    ) {}

    public function id(): int
    {
        return $this->id;
    }

    public function __get(string $name): mixed
    {
        return $this->meta[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->meta[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->meta[$name]);
    }

    public function slug(): string
    {
        $s = mb_strtolower($this->title, 'UTF-8');
        $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return trim((string)preg_replace('~[^a-z0-9]+~', '-', $s), '-');
    }

    public function excerpt(int $words = 12): string
    {
        $parts = preg_split('/\s+/', strip_tags($this->body), $words + 1) ?: [];
        if (count($parts) > $words) {
            array_pop($parts);
            return implode(' ', $parts) . '…';
        }
        return implode(' ', $parts);
    }

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug(),
            'status' => $this->status,
            'tags' => $this->tags,
            'price' => (string)$this->price,
            'author' => $this->author,
            'created' => $this->createdAt?->format(DATE_ATOM),
        ];
    }
}

/** @template T */
final class Collection implements ArrayAccess, IteratorAggregate, Countable, JsonSerializable
{
    public function __construct(private array $items = []) {}

    public static function times(int $n, callable $fn): self
    {
        return new self(array_map($fn, range(1, $n)));
    }

    public function map(callable $fn): self
    {
        return new self(array_map($fn, $this->items));
    }

    public function filter(?callable $fn = null): self
    {
        return new self(array_values($fn ? array_filter($this->items, $fn) : array_filter($this->items)));
    }

    public function reduce(callable $fn, mixed $initial = null): mixed
    {
        return array_reduce($this->items, $fn, $initial);
    }

    public function sortBy(callable $key, bool $desc = false): self
    {
        $items = $this->items;
        usort($items, static fn($a, $b) => $desc ? $key($b) <=> $key($a) : $key($a) <=> $key($b));
        return new self($items);
    }

    public function groupBy(callable $key): array
    {
        $out = [];
        foreach ($this->items as $item) {
            $out[$key($item)][] = $item;
        }
        ksort($out);
        return $out;
    }

    public function pluck(string $prop): array
    {
        return array_column(array_map(static fn($o) => get_object_vars($o), $this->items), $prop);
    }

    public function chunk(int $size): array
    {
        return array_chunk($this->items, $size);
    }

    public function offsetExists(mixed $offset): bool { return isset($this->items[$offset]); }
    public function offsetGet(mixed $offset): mixed { return $this->items[$offset] ?? null; }
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->items[] = $value;
        } else {
            $this->items[$offset] = $value;
        }
    }
    public function offsetUnset(mixed $offset): void { unset($this->items[$offset]); }
    public function getIterator(): Traversable { yield from $this->items; }
    public function count(): int { return count($this->items); }
    public function jsonSerialize(): array { return $this->items; }
    public function all(): array { return $this->items; }
}

// --------------------------------------------------------------------------
// Tiny framework: container, router, request/response, validation
// --------------------------------------------------------------------------

interface Clock { public function now(): DateTimeImmutable; }

#[Service('clock')]
final class FixedClock implements Clock
{
    private DateTimeImmutable $now;
    public function __construct() { $this->now = new DateTimeImmutable('2026-03-14 15:09:26', new DateTimeZone('Europe/Berlin')); }
    public function now(): DateTimeImmutable { return $this->now; }
}

#[Service('repo')]
final class ArticleRepository
{
    private array $rows = [];

    public function __construct(private Clock $clock)
    {
        $words = ['Lorem', 'ipsum', 'dolor', 'sit', 'amet', 'Über', 'Größe', 'naïve', 'café', 'PHP', 'Linux', 'kernel', 'scheduler'];
        $statuses = Status::cases();
        for ($i = 1; $i <= 400; $i++) {
            $title = $words[$i % 13] . ' ' . $words[($i * 5) % 13] . ' ' . $words[($i * 7) % 13] . " #$i";
            $body = '<p>' . str_repeat(implode(' ', array_slice($words, $i % 7, 6)) . '. ', 1 + $i % 5) . '</p>';
            $a = new Article($i, $title, $body, $statuses[$i % 3], array_slice($words, $i % 9, 1 + $i % 4), new Money(199 + ($i * 37) % 9000), $i % 4 ? "author$i" : null);
            $a->touch($this->clock->now()->sub(new DateInterval('PT' . ($i * 3) . 'H')));
            $a->views = ($i * 7919) % 10000;
            $this->rows[$i] = $a;
        }
    }

    public function find(int $id): ?Article { return $this->rows[$id] ?? null; }

    public function query(array $criteria = [], int $limit = 20, int $offset = 0): Collection
    {
        $rows = array_filter($this->rows, static function (Article $a) use ($criteria): bool {
            foreach ($criteria as $k => $v) {
                $ok = match ($k) {
                    'status' => $a->status === $v,
                    'tag' => in_array($v, $a->tags, true),
                    'q' => stripos($a->title, $v) !== false || str_contains($a->body, $v),
                    default => true,
                };
                if (!$ok) {
                    return false;
                }
            }
            return true;
        });
        return new Collection(array_slice(array_values($rows), $offset, $limit));
    }
}

final class Container
{
    private array $instances = [];
    private array $factories = [];

    public function set(string $id, callable $factory): void { $this->factories[$id] = $factory; }

    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            return $this->instances[$id];
        }
        if (isset($this->factories[$id])) {
            return $this->instances[$id] = ($this->factories[$id])($this);
        }
        if (!class_exists($id) && !interface_exists($id)) {
            throw new RuntimeException("Unknown service $id");
        }
        $ref = new ReflectionClass($id);
        if ($ref->isInterface()) {
            throw new RuntimeException("No binding for $id");
        }
        $args = [];
        foreach ($ref->getConstructor()?->getParameters() ?? [] as $p) {
            $t = $p->getType();
            if ($t instanceof ReflectionNamedType && !$t->isBuiltin()) {
                $args[] = $this->get($t->getName());
            } elseif ($p->isDefaultValueAvailable()) {
                $args[] = $p->getDefaultValue();
            }
        }
        $obj = $ref->newInstanceArgs($args);
        $shared = true;
        foreach ($ref->getAttributes(Service::class) as $attr) {
            $shared = $attr->newInstance()->shared;
        }
        return $shared ? ($this->instances[$id] = $obj) : $obj;
    }
}

final class Request
{
    public readonly string $method;
    public readonly string $path;
    public readonly array $query;
    public readonly array $headers;

    public function __construct(string $method, string $uri, array $headers = [], public readonly string $body = '')
    {
        $parts = parse_url($uri);
        $this->method = strtoupper($method);
        $this->path = rawurldecode($parts['path'] ?? '/');
        parse_str($parts['query'] ?? '', $q);
        $this->query = $q;
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower($k)] = trim((string)$v);
        }
        $this->headers = $h;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function json(): array
    {
        return $this->body === '' ? [] : json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
    }
}

final class Response
{
    public function __construct(public string $body = '', public int $status = 200, public array $headers = []) {}

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $status, ['Content-Type' => 'application/json']);
    }

    public function withHeader(string $k, string $v): self
    {
        $c = clone $this;
        $c->headers[$k] = $v;
        return $c;
    }

    public function send(): string
    {
        $out = sprintf("HTTP/1.1 %d %s\r\n", $this->status, $this->status === 200 ? 'OK' : ($this->status === 404 ? 'Not Found' : 'Unprocessable'));
        foreach ($this->headers as $k => $v) {
            $out .= "$k: $v\r\n";
        }
        return $out . 'Content-Length: ' . strlen($this->body) . "\r\n\r\n" . $this->body;
    }
}

final class HttpException extends RuntimeException {}

final class ValidationException extends RuntimeException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct('validation failed');
    }
}

final class Validator
{
    public static function validate(array $data, array $rules): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleset) {
            $value = $data[$field] ?? null;
            foreach (explode('|', $ruleset) as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $err = match ($name) {
                    'required' => ($value === null || $value === '') ? 'is required' : null,
                    'email' => ($value !== null && filter_var($value, FILTER_VALIDATE_EMAIL) === false) ? 'must be an email' : null,
                    'int' => ($value !== null && filter_var($value, FILTER_VALIDATE_INT) === false) ? 'must be an integer' : null,
                    'min' => ($value !== null && mb_strlen((string)$value) < (int)$arg) ? "must be at least $arg chars" : null,
                    'max' => ($value !== null && mb_strlen((string)$value) > (int)$arg) ? "must be at most $arg chars" : null,
                    'alpha' => ($value !== null && !ctype_alpha((string)$value)) ? 'must be letters only' : null,
                    'in' => ($value !== null && !in_array($value, explode(',', (string)$arg), true)) ? 'is invalid' : null,
                    'url' => ($value !== null && filter_var($value, FILTER_VALIDATE_URL) === false) ? 'must be a URL' : null,
                    default => null,
                };
                if ($err !== null) {
                    $errors[$field][] = ucfirst($field) . ' ' . $err;
                }
            }
            $clean[$field] = is_string($value) ? trim($value) : $value;
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $clean;
    }
}

final class Templates
{
    private array $cache = [];

    public function __construct(private string $dir) {}

    public function render(string $name, array $vars): string
    {
        $file = $this->cache[$name] ??= $this->dir . '/' . $name . '.php';
        $e = static fn(mixed $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            include $file;
            return (string)ob_get_clean();
        } catch (\Throwable $t) {
            ob_end_clean();
            throw $t;
        }
    }
}

final class Controller
{
    public function __construct(private ArticleRepository $repo, private Templates $view, private Clock $clock) {}

    #[Route('GET', '/articles')]
    public function index(Request $r): Response
    {
        $page = max(1, (int)$r->input('page', 1));
        $criteria = array_filter([
            'status' => Status::tryFrom((string)$r->input('status', '')),
            'tag' => $r->input('tag'),
            'q' => $r->input('q'),
        ]);
        $items = $this->repo->query($criteria, 25, ($page - 1) * 25)->sortBy(static fn(Article $a) => $a->views, true);
        $html = $this->view->render('list', ['items' => $items, 'page' => $page, 'now' => $this->clock->now(), 'title' => 'Articles']);
        return (new Response($this->view->render('layout', ['content' => $html, 'title' => 'Articles'])))
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withHeader('ETag', '"' . hash('xxh3', $html) . '"');
    }

    #[Route('GET', '/articles/{id}')]
    public function show(Request $r, string $id): Response
    {
        $a = $this->repo->find((int)$id) ?? throw new HttpException('not found', 404);
        $html = $this->view->render('show', ['a' => $a, 'related' => $this->repo->query(['tag' => $a->tags[0] ?? ''], 5)]);
        return new Response($this->view->render('layout', ['content' => $html, 'title' => $a->title]));
    }

    #[Route('GET', '/api/articles')]
    public function api(Request $r): Response
    {
        $items = $this->repo->query(array_filter(['q' => $r->input('q')]), (int)$r->input('limit', 50));
        return Response::json(['data' => $items, 'meta' => ['count' => count($items), 'generated' => $this->clock->now()->format(DATE_RFC3339_EXTENDED)]]);
    }

    #[Route('POST', '/api/articles')]
    public function store(Request $r): Response
    {
        try {
            $data = Validator::validate($r->json(), [
                'title' => 'required|min:3|max:80',
                'email' => 'required|email',
                'status' => 'required|in:draft,published,archived',
                'price' => 'required|int',
                'homepage' => 'url',
            ]);
        } catch (ValidationException $e) {
            return Response::json(['errors' => $e->errors], 422);
        }
        $a = new Article(1000, $data['title'], '', Status::from($data['status']), [], new Money((int)$data['price']));
        $a->touch($this->clock->now());
        return Response::json($a, 201);
    }
}

final class Router
{
    private array $routes = [];

    public function __construct(private Container $c) {}

    public function register(string $class): void
    {
        foreach ((new ReflectionClass($class))->getMethods() as $m) {
            foreach ($m->getAttributes(Route::class) as $attr) {
                $route = $attr->newInstance();
                $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $route->path) . '$#';
                $this->routes[$route->method][] = [$regex, [$class, $m->getName()]];
            }
        }
    }

    public function dispatch(Request $r): Response
    {
        try {
            foreach ($this->routes[$r->method] ?? [] as [$regex, [$class, $method]]) {
                if (preg_match($regex, $r->path, $m)) {
                    $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                    return $this->c->get($class)->$method($r, ...$params);
                }
            }
            throw new HttpException('no route', 404);
        } catch (HttpException $e) {
            return new Response('<h1>' . $e->getCode() . '</h1>', $e->getCode() ?: 404);
        }
    }
}

// --------------------------------------------------------------------------
// Templates (written to disk so include/compile/opcache paths are exercised)
// --------------------------------------------------------------------------

$tplDir = sys_get_temp_dir() . '/php-pgo-' . getmypid();
@mkdir($tplDir, 0700, true);
file_put_contents("$tplDir/layout.php", <<<'TPL'
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title><?= $e($title) ?> | Example</title></head>
<body>
<nav><?php foreach (['Home' => '/', 'Articles' => '/articles', 'About' => '/about'] as $label => $href): ?>
<a href="<?= $e($href) ?>"<?= $href === '/articles' ? ' class="active"' : '' ?>><?= $e($label) ?></a>
<?php endforeach; ?></nav>
<main><?= $content ?></main>
<footer>&copy; <?= date('Y') ?></footer>
</body>
</html>
TPL);
file_put_contents("$tplDir/list.php", <<<'TPL'
<h1><?= $e($title) ?> <small>page <?= (int)$page ?></small></h1>
<?php if (count($items) === 0): ?><p>No results.</p><?php else: ?>
<table>
<?php foreach ($items as $i => $a): ?>
  <tr class="<?= $i % 2 ? 'odd' : 'even' ?> status-<?= $e($a->status->value) ?>">
    <td><a href="/articles/<?= $a->id() ?>-<?= $e($a->slug()) ?>"><?= $e($a->title) ?></a></td>
    <td><?= $e($a->excerpt()) ?></td>
    <td><?= $e(implode(', ', $a->tags)) ?></td>
    <td><?= $e((string)$a->price) ?></td>
    <td><?= $a->createdAt()?->diff($now)->days ?> days ago</td>
    <td><?= number_format((int)$a->views) ?></td>
  </tr>
<?php endforeach; ?>
</table>
<?php endif; ?>
TPL);
file_put_contents("$tplDir/show.php", <<<'TPL'
<article>
<h1><?= $e($a->title) ?></h1>
<p class="meta"><?= $e($a->status->label()) ?> &middot; <?= $e($a->author ?? 'anonymous') ?> &middot; <?= $a->createdAt()?->format('l, d. F Y H:i') ?></p>
<?= $a->body ?>
<ul><?php foreach ($related as $r): ?><li><?= $e(sprintf('%s (%s)', $r->title, $r->price)) ?></li><?php endforeach; ?></ul>
</article>
TPL);

// --------------------------------------------------------------------------
// Workloads
// --------------------------------------------------------------------------

function web_requests(Router $router, int $n): int
{
    $paths = [
        ['GET', '/articles?page=1'],
        ['GET', '/articles?page=2&status=published'],
        ['GET', '/articles?tag=PHP&q=Linux'],
        ['GET', '/articles/42'],
        ['GET', '/articles/7'],
        ['GET', '/articles/99999'],
        ['GET', '/api/articles?limit=40'],
        ['GET', '/api/articles?q=kernel&limit=10'],
        ['GET', '/nope/404'],
    ];
    $bodies = [
        json_encode(['title' => 'New post about the scheduler', 'email' => 'dev@example.org', 'status' => 'draft', 'price' => '1299', 'homepage' => 'https://example.org/x']),
        json_encode(['title' => 'x', 'email' => 'broken', 'status' => 'nope', 'price' => 'abc']),
    ];
    $len = 0;
    for ($i = 0; $i < $n; $i++) {
        [$m, $u] = $paths[$i % count($paths)];
        $len += strlen($router->dispatch(new Request($m, $u, ['Accept' => 'text/html', 'User-Agent' => 'pgo/1.0']))->send());
        if ($i % 3 === 0) {
            $len += strlen($router->dispatch(new Request('POST', '/api/articles', ['Content-Type' => 'application/json'], $bodies[$i % 2]))->send());
        }
    }
    return $len;
}

function data_processing(ArticleRepository $repo, int $n): int
{
    $acc = 0;
    for ($i = 0; $i < $n; $i++) {
        $all = $repo->query([], 400);
        $byStatus = $all->groupBy(static fn(Article $a) => $a->status->value);
        $total = $all->reduce(static fn(?Money $c, Article $a) => $c ? $c->add($a->price) : $a->price);
        $titles = $all->map(static fn(Article $a) => $a->title)->all();
        sort($titles, SORT_NATURAL | SORT_FLAG_CASE);
        $tagCounts = array_count_values(array_merge(...array_map(static fn(Article $a) => $a->tags, $all->all())));
        arsort($tagCounts);
        $top = array_slice($tagCounts, 0, 5, true);
        $index = array_combine(array_map(static fn(Article $a) => $a->slug(), $all->all()), $all->all());
        $acc += count($byStatus) + $total->cents + count($titles) + array_sum($top) + count($index);

        $rows = array_map(static fn(Article $a) => $a->jsonSerialize(), $all->all());
        $json = json_encode($rows, JSON_PRETTY_PRINT);
        $back = json_decode($json, true);
        $ser = serialize($back);
        $acc += strlen($json) + count(unserialize($ser)) + strlen(var_export(array_slice($back, 0, 5), true));

        $csv = fopen('php://temp', 'w+');
        foreach ($rows as $row) {
            fputcsv($csv, [$row['id'], $row['title'], $row['status']->value ?? $row['status'], implode('|', $row['tags']), $row['price']], ',', '"', '');
        }
        rewind($csv);
        while (($line = fgetcsv($csv, null, ',', '"', '')) !== false) {
            $acc += (int)$line[0];
        }
        fclose($csv);
    }
    return $acc;
}

function strings_and_text(int $n): int
{
    $acc = 0;
    $text = "Größenwahn café naïve Ünïcödé — The quick brown fox jumps over the lazy dog. Lorem ipsum dolor sit amet, consectetur adipiscing elit. ";
    $long = str_repeat($text, 20);
    for ($i = 0; $i < $n; $i++) {
        $acc += mb_strlen($long) + mb_strpos($long, 'Ünïcödé') + strlen(mb_strtoupper($text)) + strlen(mb_substr($long, 100, 200));
        $acc += strlen(ucwords(strtolower($text))) + strlen(wordwrap($long, 72, "\n", true)) + substr_count($long, 'fox');
        $acc += strlen(str_pad((string)$i, 10, '0', STR_PAD_LEFT)) + strlen(sprintf('%05.2f|%-10s|%x|%b|%e', $i / 7, 'abc', $i, $i, $i * 1.5));
        $acc += strlen(htmlspecialchars("<a href=\"?q=$i&x=1\">O'Reilly & Sons</a>")) + strlen(html_entity_decode('&lt;p&gt;&amp;&quot;&#039;&euro;'));
        $acc += strlen(strip_tags('<p>Hello <b>world</b> <script>x()</script></p>')) + strlen(nl2br("a\nb\nc"));
        $acc += strlen(base64_encode(random_bytes(16) . $text)) + strlen(bin2hex(substr($text, 0, 32))) + strlen(urlencode($text)) + strlen(rawurlencode($text));
        $acc += strlen(md5($text)) + strlen(sha1($text)) + crc32($text) + strlen(hash('sha256', $long)) + strlen(hash_hmac('sha256', $text, 'secret'));
        $acc += strlen(str_replace(['fox', 'dog', 'lazy'], ['cat', 'mouse', 'busy'], $long)) + strlen(strtr($text, 'aeiou', 'AEIOU'));
        $acc += levenshtein('kitten', 'sitting') + similar_text('World', 'Word') + strlen(soundex('Robert')) + strlen(metaphone('Thompson'));
        $acc += strlen(implode(',', array_map('trim', explode(',', ' a , b ,c ,d , e ')))) + strnatcasecmp("img12.png", "IMG10.png");
        $acc += preg_match_all('/\b(\p{Lu}\p{Ll}+)\b/u', $long, $m) + count(preg_split('/[\s,.;—]+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
        $acc += strlen((string)preg_replace_callback('/\d+/', static fn($m) => (string)($m[0] * 2), "a1 b22 c333 d4444 $i"));
        $acc += (int)ctype_digit((string)$i) + (int)ctype_alnum("abc$i") + (int)is_numeric("1e$i");
        $acc += strlen(number_format($i * 1234.5678, 2)) + (int)filter_var("$i", FILTER_VALIDATE_INT) + strlen((string)intdiv($i + 100, 7));
        $acc += strlen(gzdeflate($long, 6)) + strlen(gzinflate(gzdeflate($text)));
    }
    return $acc;
}

function dates(int $n): int
{
    $acc = 0;
    $tz = new DateTimeZone('America/New_York');
    $base = new DateTimeImmutable('2026-01-31 08:00:00', new DateTimeZone('UTC'));
    for ($i = 0; $i < $n; $i++) {
        $d = $base->modify("+$i days")->setTimezone($tz);
        $acc += strlen($d->format('D, d M Y H:i:s O')) + (int)$d->format('N') + $d->getTimestamp() % 1000;
        $acc += $base->diff($d)->days + strlen(date('Y-m-d', strtotime("+$i weeks", 1700000000)));
        $acc += (int)(new DateTimeImmutable('last day of next month', $tz))->format('j');
        $acc += strlen((DateTimeImmutable::createFromFormat('d/m/Y H:i', '15/08/2026 13:45', $tz) ?: $base)->format(DATE_ATOM));
        $acc += checkdate(2, 29, 2024 + $i % 4) ? 1 : 0;
    }
    return $acc;
}

function generators_and_spl(int $n): int
{
    $gen = static function (int $max): Generator {
        for ($i = 0; $i < $max; $i++) {
            $cmd = yield $i => $i * $i;
            if ($cmd === 'stop') {
                return;
            }
        }
    };
    $acc = 0;
    for ($r = 0; $r < $n; $r++) {
        foreach ($gen(200) as $k => $v) {
            $acc += $k + $v;
        }
        $heap = new \SplPriorityQueue();
        $stack = new \SplStack();
        $storage = new \SplObjectStorage();
        $fixed = new \SplFixedArray(256);
        $ao = new \ArrayObject(['b' => 2, 'a' => 1, 'c' => 3]);
        for ($i = 0; $i < 256; $i++) {
            $heap->insert("job$i", ($i * 31) % 97);
            $stack->push($i);
            $o = new \stdClass();
            $o->i = $i;
            $storage[$o] = $i;
            $fixed[$i] = $i * 2;
        }
        while (!$heap->isEmpty()) {
            $acc += strlen($heap->extract());
        }
        $acc += $stack->pop() + count($storage) + array_sum($fixed->toArray());
        $ao->ksort();
        $acc += count(iterator_to_array(new \LimitIterator(new \ArrayIterator(range(1, 100)), 10, 20)));
        $acc += array_sum(iterator_to_array($ao));
        $it = new \CallbackFilterIterator(new \ArrayIterator(range(1, 300)), static fn($v) => $v % 3 === 0);
        $acc += iterator_count($it);
    }
    return $acc;
}

function xml_and_html(int $n): int
{
    $acc = 0;
    $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Feed</title>';
    for ($i = 0; $i < 30; $i++) {
        $rss .= "<item><title>Item $i &amp; more</title><link>https://example.org/$i</link><pubDate>Mon, 0" . ($i % 9 + 1) . " Mar 2026 10:00:00 +0000</pubDate><category>c" . ($i % 4) . "</category></item>";
    }
    $rss .= '</channel></rss>';
    $html = '<!DOCTYPE html><html><head><title>t</title></head><body><div id="main" class="c">'
        . str_repeat('<article class="post"><h2><a href="/p">Post</a></h2><p>Text <em>with</em> <span data-x="1">markup</span> &amp; entities.</p></article>', 40)
        . '</div></body></html>';
    for ($i = 0; $i < $n; $i++) {
        $sx = simplexml_load_string($rss);
        foreach ($sx->channel->item as $item) {
            $acc += strlen((string)$item->title) + strlen((string)$item->link);
        }
        $acc += count($sx->xpath('//item[category="c1"]'));

        $doc = new \DOMDocument();
        $doc->loadXML($rss);
        $xp = new \DOMXPath($doc);
        $acc += $xp->query('//item/title')->length + strlen($doc->saveXML());

        if (class_exists(\Dom\HTMLDocument::class)) {
            $h = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
            $acc += $h->querySelectorAll('article.post a')->length + strlen($h->saveHtml());
        }

        $w = new \XMLWriter();
        $w->openMemory();
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('sitemap');
        for ($j = 0; $j < 50; $j++) {
            $w->startElement('url');
            $w->writeElement('loc', "https://example.org/page/$j?x=1&y=2");
            $w->writeElement('priority', (string)round(1 / ($j + 1), 2));
            $w->endElement();
        }
        $w->endElement();
        $acc += strlen($w->outputMemory());
    }
    return $acc;
}

function urls_and_crypto(int $n): int
{
    $acc = 0;
    $key = hash('sha256', 'pgo-training-key', true);
    $urls = ['https://user:pw@example.org:8443/a/b/../c/./d?x=1&y[]=2&y[]=3#frag', 'http://例え.テスト/パス?q=値', 'https://example.com/search?q=php+8.5&page=2'];
    for ($i = 0; $i < $n; $i++) {
        foreach ($urls as $u) {
            $p = parse_url($u);
            $acc += count($p ?: []);
            parse_str($p['query'] ?? '', $q);
            $acc += strlen(http_build_query($q + ['i' => $i, 'arr' => ['a' => 1, 'b' => [2, 3]]]));
            if (class_exists(\Uri\Rfc3986\Uri::class)) {
                $uri = \Uri\Rfc3986\Uri::parse($u);
                $acc += $uri ? strlen($uri->toString()) : 0;
            }
            if (class_exists(\Uri\WhatWg\Url::class)) {
                $url = \Uri\WhatWg\Url::parse($u);
                $acc += $url ? strlen($url->toAsciiString()) : 0;
            }
        }
        $iv = random_bytes(12);
        $ct = openssl_encrypt("session-data-$i", 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        $acc += strlen((string)openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag));
        if ($i % 64 === 0) {
            $acc += strlen(password_hash("pw$i", PASSWORD_BCRYPT, ['cost' => 4]));
        }
        $acc += strlen(bin2hex(random_bytes(16))) + random_int(0, 10);
        $rnd = new \Random\Randomizer(new \Random\Engine\Xoshiro256StarStar($i));
        $acc += count($rnd->shuffleArray(range(1, 50))) + strlen($rnd->getBytesFromString('abcdef0123456789', 16));
        $acc += strlen(uniqid('', true)) + strlen(session_create_id() ?: '');
    }
    return $acc;
}

function exceptions_and_dynamic(int $n): int
{
    $acc = 0;
    $ops = [
        'add' => static fn(int $a, int $b): int => $a + $b,
        'div' => static fn(int $a, int $b): int => intdiv($a, $b),
        'pow' => static fn(int $a, int $b): int => ($a % 100) ** min($b, 5),
    ];
    $strlen = strlen(...);
    for ($i = 0; $i < $n; $i++) {
        foreach ($ops as $name => $op) {
            try {
                $acc += $op($i, $i % 5);
            } catch (\DivisionByZeroError $e) {
                $acc += strlen($e->getMessage());
            } finally {
                $acc++;
            }
        }
        try {
            throw new RuntimeException("fail $i", $i, new InvalidArgumentException('inner'));
        } catch (RuntimeException $e) {
            $acc += $e->getCode() + count($e->getTrace()) + strlen($e->getPrevious()?->getMessage() ?? '');
        }
        $method = $i % 2 ? 'strtoupper' : 'strtolower';
        $acc += $strlen($method("MiXeD$i")) + strlen(call_user_func_array('str_repeat', ['ab', 3]));
        $obj = new class($i) {
            public function __construct(public int $v) {}
            public function __call(string $m, array $a): int { return $this->v + count($a); }
            public static function __callStatic(string $m, array $a): int { return count($a); }
        };
        $acc += $obj->anything(1, 2) + $obj::other(1) + ($obj->v <=> 10);
        [$a, [$b, $c]] = [$i, [$i + 1, $i + 2]];
        ['x' => $x, 'y' => $y] = ['x' => $a, 'y' => $b];
        $acc += $a + $b + $c + $x + $y + (function () { return $this->v; })->call($obj);
        $s = compact('a', 'b', 'c');
        $acc += array_sum($s) + count(func_get_args());
    }
    return $acc;
}

// --------------------------------------------------------------------------
// Run
// --------------------------------------------------------------------------

try {
    $container = new Container();
    $container->set(Clock::class, static fn() => new FixedClock());
    $container->set(Templates::class, static fn() => new Templates($tplDir));
    $router = new Router($container);
    $router->register(Controller::class);
    $repo = $container->get(ArticleRepository::class);

    $verbose = (bool)getenv('PGO_VERBOSE');
    $run = static function (string $name, callable $fn) use (&$sink, $verbose): void {
        $t = hrtime(true);
        $sink += $fn();
        if ($verbose) {
            fprintf(STDERR, "%-24s %8.1f ms\n", $name, (hrtime(true) - $t) / 1e6);
        }
    };
    $run('web_requests', static fn() => web_requests($router, 12000 * $scale));
    $run('data_processing', static fn() => data_processing($repo, 60 * $scale));
    $run('strings_and_text', static fn() => strings_and_text(4000 * $scale));
    $run('dates', static fn() => dates(10000 * $scale));
    $run('generators_and_spl', static fn() => generators_and_spl(500 * $scale));
    $run('xml_and_html', static fn() => xml_and_html(300 * $scale));
    $run('urls_and_crypto', static fn() => urls_and_crypto(3000 * $scale));
    $run('exceptions_and_dynamic', static fn() => exceptions_and_dynamic(40000 * $scale));
} finally {
    array_map('unlink', glob("$tplDir/*.php") ?: []);
    @rmdir($tplDir);
}

echo "pgo-training done: ", $sink & 0xffffff, "\n";
