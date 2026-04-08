<?php

declare(strict_types=1);

/**
 * Horde Template system. Adapted from bTemplate by Brian Lozier
 * <brian@massassi.net>.
 *
 * Horde_Template provides a basic template engine with tags, loops,
 * and if conditions. However, it is also a simple interface with
 * several essential functions: set(), fetch(), and
 * parse(). Subclasses or decorators can implement (or delegate) these
 * three methods, plus the options api, and easily implement other
 * template engines (PHP code, XSLT, etc.) without requiring usage
 * changes.
 *
 * Compilation code adapted from code written by Bruno Pedro <bpedro@ptm.pt>.
 *
 * Copyright 2002-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @author  Chuck Hagenbuch <chuck@horde.org>
 * @author  Michael Slusarz <slusarz@horde.org>
 */

namespace Horde\Template;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;

class Template
{
    /**
     * The identifier to use for memory-only templates.
     */
    public const TEMPLATE_STRING = '**string';

    /**
     * Option values.
     *
     * @var array<string, mixed>
     */
    protected array $options = [];

    /**
     * Tag (scalar) values.
     *
     * @var array<string, string>
     */
    protected array $scalars = [];

    /**
     * Loop tag values.
     *
     * @var array<string, array>
     */
    protected array $arrays = [];

    /**
     * Path to template source.
     */
    protected ?string $templateFile = null;

    /**
     * Template source.
     */
    protected ?string $template = null;

    /**
     * Foreach variable mappings.
     *
     * @var array<string, int>
     */
    protected array $foreachMap = [];

    /**
     * Foreach variable incrementor.
     */
    protected int $foreachVar = 0;

    /**
     * preg_match() cache.
     *
     * @var array<string, array>
     */
    protected array $pregcache = [];

    /**
     * Constructor.
     */
    public function __construct(
        protected string $basepath = '',
        protected ?CacheInterface $cache = null,
        protected readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * Sets an option.
     *
     * Currently available options are:
     *   'debug'        - Output debugging information to screen
     *   'forcecompile' - Force a compilation on every page load
     *   'gettext'      - Activate gettext detection
     */
    public function setOption(string $option, mixed $val): void
    {
        $this->options[$option] = $val;
    }

    /**
     * Set the template contents to a string.
     */
    public function setTemplate(string $template): void
    {
        $this->template = $template;
        $this->parseTemplate();
        $this->templateFile = self::TEMPLATE_STRING;
    }

    /**
     * Returns an option's value.
     */
    public function getOption(string $option): mixed
    {
        return $this->options[$option] ?? null;
    }

    /**
     * Sets a tag, loop, or if variable.
     *
     * @param string|array<string, mixed> $tag  Either the tag name or a hash
     *                                          with tag names as keys and tag
     *                                          values as values.
     * @param mixed $var  The value to replace the tag with.
     */
    public function set(string|array $tag, mixed $var = null): void
    {
        if (is_array($tag)) {
            foreach ($tag as $tTag => $tVar) {
                $this->set($tTag, $tVar);
            }
        } elseif (is_array($var)) {
            $this->arrays[$tag] = $var;
        } else {
            $this->scalars[$tag] = (string) $var;
        }
    }

    /**
     * Returns the value of a tag or loop.
     *
     * @return mixed  The tag value or null if the tag hasn't been set yet.
     */
    public function get(string $tag): mixed
    {
        if (isset($this->arrays[$tag])) {
            return $this->arrays[$tag];
        }

        if (isset($this->scalars[$tag])) {
            return $this->scalars[$tag];
        }

        return null;
    }

    /**
     * Fetches a template from the specified file and return the parsed
     * contents.
     */
    public function fetch(?string $filename = null): string
    {
        $file = $this->basepath . $filename;
        $force = $this->getOption('forcecompile');

        if ($filename !== null && ($file !== $this->templateFile)) {
            $this->template = $this->templateFile = null;
        }

        /* First, check for a cached compiled version. */
        $parts = [
            'horde_template',
            filemtime($file),
            $file,
        ];
        if ($this->getOption('gettext')) {
            $parts[] = setlocale(LC_ALL, '0');
        }
        $cacheid = implode('|', $parts);

        if (!$force && $this->template === null && $this->cache) {
            $this->template = $this->cache->get($cacheid);
        }

        /* Parse and compile the template. */
        if ($force || $this->template === null) {
            $this->template = str_replace("\n", " \n", file_get_contents($file));
            $this->parseTemplate();
            if ($this->cache) {
                $this->cache->set($cacheid, $this->template);
                $this->logger->debug(sprintf('Saved compiled template file for "%s".', $file));
            }
        }

        $this->templateFile = $file;

        /* Template debugging. */
        if ($this->getOption('debug')) {
            echo '<pre>' . htmlspecialchars($this->template) . '</pre>';
        }

        return $this->parse();
    }

    /**
     * Parses all variables/tags in the template.
     */
    public function parse(?string $contents = null): string
    {
        if ($contents !== null) {
            $this->setTemplate(str_replace("\n", " \n", $contents));
        }

        /* Evaluate the compiled template and return the output. */
        ob_start();
        eval('?>' . $this->template);

        return $contents === null
            ? ob_get_clean()
            : str_replace(" \n", "\n", ob_get_clean());
    }

    /**
     * Parses all variables/tags in the template.
     */
    protected function parseTemplate(): void
    {
        // Escape XML instructions.
        $this->template = preg_replace('/\?>|<\?/', '<?php echo \'$0\' ?>', $this->template);

        // Parse gettext tags, if the option is enabled.
        if ($this->getOption('gettext')) {
            $this->parseGettext();
        }

        // Process ifs.
        $this->parseIf();

        // Process loops and arrays.
        $this->parseLoop();

        // Process base scalar tags. Needs to be after parseLoop() as we
        // rely on foreachMap.
        $this->parseTags();

        // Finally, process any associative array scalar tags.
        $this->parseAssociativeTags();
    }

    /**
     * Parses gettext tags.
     */
    protected function parseGettext(): void
    {
        if (preg_match_all("/<gettext>(.+?)<\/gettext>/s", $this->template, $matches, PREG_SET_ORDER)) {
            $replace = [];
            foreach ($matches as $val) {
                $code = 'echo _(\'' . str_replace("'", "\\'", $val[1]) . '\');';
                ob_start();
                eval($code);
                $replace[$val[0]] = ob_get_clean();
            }

            $this->doReplace($replace);
        }
    }

    /**
     * Parses 'if' statements.
     */
    protected function parseIf(?string $key = null): void
    {
        $replace = [];

        foreach ($this->doSearch('if', $key) as $val) {
            $replace[$val[0]] = '<?php if (!empty(' . $this->generatePHPVar('scalars', $val[1]) . ') || !empty(' . $this->generatePHPVar('arrays', $val[1]) . ')): ?>';
            $replace[$val[2]] = '<?php endif; ?>';

            // Check for else statement.
            foreach ($this->doSearch('else', $key) as $val2) {
                $replace[$val2[0]] = '<?php else: ?>';
                $replace[$val2[2]] = '';
            }
        }

        $this->doReplace($replace);
    }

    /**
     * Parses the given array for any loops or other uses of the array.
     */
    protected function parseLoop(?string $key = null): void
    {
        $replace = [];

        foreach ($this->doSearch('loop', $key) as $val) {
            $divider = null;

            // See if we have a divider.
            if (preg_match("/<divider:" . $val[1] . ">(.*)<\/divider:" . $val[1] . ">/sU", $this->template, $m)) {
                $divider = $m[1];
                $replace[$m[0]] = '';
            }

            if (!isset($this->foreachMap[$val[1]])) {
                $this->foreachMap[$val[1]] = ++$this->foreachVar;
            }
            $varId = $this->foreachMap[$val[1]];
            $var = $this->generatePHPVar('arrays', $val[1]);

            $replace[$val[0]] = '<?php '
                . ($divider ? '$i' . $varId . ' = count(' . $var . '); ' : '')
                . 'foreach (' . $this->generatePHPVar('arrays', $val[1]) . ' as $k' . $varId . ' => $v' . $varId . '): ?>';
            $replace[$val[2]] = '<?php '
                . ($divider ? 'if (--$i' . $varId . ' != 0) { echo \'' . $divider . '\'; }; ' : '')
                . 'endforeach; ?>';

            // Parse ifs.
            $this->parseIf($val[1]);

            // Parse interior loops.
            $this->parseLoop($val[1]);

            // Replace scalars.
            $this->parseTags($val[1]);
        }

        $this->doReplace($replace);
    }

    /**
     * Replaces 'tag' tags with their PHP equivalents.
     */
    protected function parseTags(?string $key = null): void
    {
        $replace = [];

        foreach ($this->doSearch('tag', $key, true) as $val) {
            $replaceText = '<?php ';
            if (isset($this->foreachMap[$val[1]])) {
                $var = $this->foreachMap[$val[1]];
                $replaceText .= 'if (isset($v' . $var . ')) { echo is_array($v' . $var . ') ? $k' . $var . ' : $v' . $var . '; } else';
            }
            $var = $this->generatePHPVar('scalars', $val[1]);
            $replace[$val[0]] = $replaceText . 'if (isset(' . $var . ')) { echo ' . $var . '; } ?>';
        }

        $this->doReplace($replace);
    }

    /**
     * Parse associative tags (i.e. <tag:foo.bar />).
     */
    protected function parseAssociativeTags(): void
    {
        $replace = [];

        foreach ($this->pregcache['tag'] as $key => $val) {
            $parts = explode('.', $val[1]);
            $var = '$this->arrays[\'' . $parts[0] . '\'][\'' . $parts[1] . '\']';
            $replace[$val[0]] = '<?php if (isset(' . $var . ')) { echo ' . $var . '; } ?>';
            unset($this->pregcache['tag'][$key]);
        }

        $this->doReplace($replace);
    }

    /**
     * Output the correct PHP variable string for use in template space.
     */
    protected function generatePHPVar(string $tag, string $key): string
    {
        $out = '';

        $a = explode('.', $key);
        $aCount = count($a);

        if ($aCount === 1) {
            $out = match ($tag) {
                'arrays' => '$this->arrays',
                'scalars' => '$this->scalars',
                default => '',
            };
        } else {
            $out = '$v' . $this->foreachMap[implode('.', array_slice($a, 0, -1))];
        }

        return $out . '[\'' . end($a) . '\']';
    }

    /**
     * Search for template tags.
     *
     * @return list<array>
     */
    protected function doSearch(string $tag, ?string $key, bool $noclose = false): array
    {
        $out = [];
        $level = ($key === null) ? 0 : substr_count($key, '.') + 1;

        if (!isset($this->pregcache[$key])) {
            $regex = $noclose
                ? "/<" . $tag . ":(.+?)\s\/>/"
                : "/<" . $tag . ":([^>]+)>/";
            preg_match_all($regex, $this->template, $this->pregcache[$tag], PREG_SET_ORDER);
        }

        foreach ($this->pregcache[$tag] as $pkey => $val) {
            $valLevel = substr_count($val[1], '.');
            $add = false;
            if ($key === null) {
                $add = !$valLevel;
            } else {
                $add = ($valLevel === $level)
                    && (str_starts_with($val[1], $key . '.'));
            }
            if ($add) {
                if (!$noclose) {
                    $val[2] = '</' . $tag . ':' . $val[1] . '>';
                }
                $out[] = $val;
                unset($this->pregcache[$tag][$pkey]);
            }
        }

        return $out;
    }

    /**
     * Replace template tags.
     *
     * @param array<string, string> $replace
     */
    protected function doReplace(array $replace): void
    {
        if (empty($replace)) {
            return;
        }

        $search = [];

        foreach (array_keys($replace) as $val) {
            $search[] = '/' . preg_quote($val, '/') . '/';
        }

        $this->template = preg_replace($search, array_values($replace), $this->template);
    }
}
