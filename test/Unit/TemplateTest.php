<?php

declare(strict_types=1);

/**
 * Copyright 2002-2026 The Horde Project (http://www.horde.org/)
 *
 * See the enclosed file LICENSE for license information (LGPL). If you
 * did not receive this file, see http://www.horde.org/licenses/lgpl21.
 *
 * @category   Horde
 * @package    Template
 * @subpackage UnitTests
 * @license    http://www.horde.org/licenses/lgpl21 LGPL 2.1
 */

namespace Horde\Template\Test\Unit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\SimpleCache\CacheInterface;
use Horde\Template\Template;

#[CoversClass(Template::class)]
class TemplateTest extends TestCase
{
    public function testAssociativeArray(): void
    {
        $template = new Template();

        $template->set('foo', ['one' => 'one', 'two' => 2]);

        $this->assertEquals(
            'one 2 ',
            $template->parse('<tag:foo.one /> <tag:foo.two /> <tag:foo />')
        );
    }

    public function testIfArray(): void
    {
        $template = new Template();

        $template->set('foo', ['one', 'two', 'three']);
        $template->set('bar', []);

        $this->assertEquals(
            "one two three \nelse",
            $template->parse("<if:foo><loop:foo><tag:foo /> </loop:foo></if:foo>\n<if:bar><loop:bar><tag:bar /></loop:bar><else:bar>else</else:bar></if:bar>")
        );
    }

    public function testSimpleArray(): void
    {
        $template = new Template();

        $template->set('string', ['one', 'two', 'three']);
        $template->set('int', [1, 2, 3]);

        $this->assertEquals(
            "one two three \n1 2 3 ",
            $template->parse("<loop:string><tag:string /> </loop:string>\n<loop:int><tag:int /> </loop:int>")
        );
    }

    public function testDivider(): void
    {
        $template = new Template();

        $template->set('a', ['a', 'b', 'c', 'd']);

        $this->assertEquals(
            'a,b,c,d',
            $template->parse('<loop:a><divider:a>,</divider:a><tag:a /></loop:a>')
        );
    }

    public function testIfElse(): void
    {
        $template = new Template();

        $template->set('foo', true);
        $template->set('bar', false);
        $template->set('baz', 'baz');

        $this->assertEquals(
            "foo\n\nfalse\nbaz",
            $template->parse("<if:foo>foo</if:foo>\n<if:bar>bar</if:bar>\n<if:bar>true<else:bar>false</else:bar></if:bar>\n<if:baz><tag:baz /></if:baz>")
        );
    }

    public function testIterator(): void
    {
        $template = new Template();

        $s = ['one', 'two', 'three'];
        $i = [1, 2, 3];
        $a = ['one' => 'one', 'two' => 2];

        $template->set('s', $s);
        $template->set('i', $i);
        $template->set('a', $a);

        $this->assertEquals(
            "one,two,three,\n1,2,3,\none,2,",
            $template->parse("<loop:s><tag:s />,</loop:s>\n<loop:i><tag:i />,</loop:i>\n<tag:a.one />,<tag:a.two />,<tag:a />")
        );
    }

    public function testScalar(): void
    {
        $template = new Template();

        $template->set('one', 'one');
        $template->set('two', 2);

        $this->assertEquals(
            "one\n2",
            $template->parse("<tag:one />\n<tag:two />")
        );
    }

    public function testSetAndGetOption(): void
    {
        $template = new Template();

        $this->assertNull($template->getOption('debug'));

        $template->setOption('debug', true);
        $this->assertTrue($template->getOption('debug'));

        $template->setOption('forcecompile', false);
        $this->assertFalse($template->getOption('forcecompile'));
    }

    public function testGetReturnsNullForUnsetTag(): void
    {
        $template = new Template();

        $this->assertNull($template->get('nonexistent'));
    }

    public function testGetReturnsScalar(): void
    {
        $template = new Template();

        $template->set('name', 'value');
        $this->assertSame('value', $template->get('name'));
    }

    public function testGetReturnsArray(): void
    {
        $template = new Template();

        $data = ['a', 'b', 'c'];
        $template->set('items', $data);
        $this->assertSame($data, $template->get('items'));
    }

    public function testSetWithHashOfTags(): void
    {
        $template = new Template();

        $template->set([
            'name' => 'Alice',
            'age' => '30',
        ]);

        $this->assertEquals(
            'Alice is 30',
            $template->parse('<tag:name /> is <tag:age />')
        );
    }

    public function testSetTemplate(): void
    {
        $template = new Template();

        $template->set('greeting', 'Hello');
        $template->setTemplate('<tag:greeting /> World');

        $this->assertEquals('Hello World', $template->parse());
    }

    public function testFetchFromFile(): void
    {
        $tmpDir = sys_get_temp_dir();
        $tmpFile = tempnam($tmpDir, 'tpl_');
        file_put_contents($tmpFile, '<tag:name /> is <tag:role />');

        try {
            $template = new Template();
            $template->set('name', 'Alice');
            $template->set('role', 'admin');

            $result = $template->fetch($tmpFile);
            $this->assertEquals('Alice is admin', $result);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFetchWithCache(): void
    {
        $tmpDir = sys_get_temp_dir();
        $tmpFile = tempnam($tmpDir, 'tpl_');
        file_put_contents($tmpFile, '<tag:val />');

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn(null);
        $cache->expects($this->once())->method('set');

        try {
            $template = new Template(cache: $cache);
            $template->set('val', 'cached');

            $result = $template->fetch($tmpFile);
            $this->assertEquals('cached', $result);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFetchCacheHit(): void
    {
        $tmpDir = sys_get_temp_dir();
        $tmpFile = tempnam($tmpDir, 'tpl_');
        file_put_contents($tmpFile, '<tag:val />');

        $compiled = '<?php echo $this->scalars[\'val\']; ?>';

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('get')->willReturn($compiled);
        $cache->expects($this->never())->method('set');

        try {
            $template = new Template(cache: $cache);
            $template->set('val', 'from-cache');

            $result = $template->fetch($tmpFile);
            $this->assertStringContainsString('from-cache', $result);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFetchWithForceCompile(): void
    {
        $tmpDir = sys_get_temp_dir();
        $tmpFile = tempnam($tmpDir, 'tpl_');
        file_put_contents($tmpFile, '<tag:x />');

        try {
            $template = new Template();
            $template->setOption('forcecompile', true);
            $template->set('x', 'forced');

            $result = $template->fetch($tmpFile);
            $this->assertEquals('forced', $result);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFetchWithDebugOutput(): void
    {
        $tmpDir = sys_get_temp_dir();
        $tmpFile = tempnam($tmpDir, 'tpl_');
        file_put_contents($tmpFile, '<tag:d />');

        try {
            $template = new Template();
            $template->setOption('debug', true);
            $template->set('d', 'debugval');

            ob_start();
            $result = $template->fetch($tmpFile);
            $debugOutput = ob_get_clean();

            $this->assertEquals('debugval', $result);
            $this->assertStringContainsString('<pre>', $debugOutput);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testConstructorWithBasepath(): void
    {
        $tmpDir = sys_get_temp_dir() . '/';
        $tmpFile = tempnam($tmpDir, 'tpl_');
        $basename = basename($tmpFile);
        file_put_contents($tmpFile, '<tag:v />');

        try {
            $template = new Template(basepath: $tmpDir);
            $template->set('v', 'based');

            $result = $template->fetch($basename);
            $this->assertEquals('based', $result);
        } finally {
            unlink($tmpFile);
        }
    }

    public function testFetchSameFileTwiceUsesCompiledCache(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'tpl_');
        file_put_contents($tmpFile, '<tag:n />');

        try {
            $template = new Template();
            $template->set('n', 'first');

            $result1 = $template->fetch($tmpFile);
            $this->assertEquals('first', $result1);

            $template->set('n', 'second');
            $result2 = $template->fetch($tmpFile);
            $this->assertEquals('second', $result2);
        } finally {
            unlink($tmpFile);
        }
    }
}
