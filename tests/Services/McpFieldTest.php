<?php

use craft\base\InputSchemaFieldInterface;
use craft\base\McpOutputFieldInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\mcp\capabilities\Elements;
use craft\services\UserPermissions;
use Mcp\Exception\ToolCallException;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\fields\HyperField;
use verbb\hyper\links\Email;
use verbb\hyper\links\Embed;
use verbb\hyper\links\Entry as EntryLink;
use verbb\hyper\links\Passive;
use verbb\hyper\links\Site as SiteLink;
use verbb\hyper\links\Url;

uses()->group('mcp');

beforeEach(function() {
    if (!interface_exists(McpOutputFieldInterface::class)) {
        $this->markTestSkipped('Hyper’s MCP field support needs Craft 5.12.1 or later.');
    }

    $this->identity = Craft::$app->getUser()->getIdentity();
    $this->admin = User::find()->admin()->one();
    Craft::$app->getUser()->setIdentity($this->admin);

    $this->tools = fn(): Elements => Craft::$app->get('mcp')->getCapabilityContainer()->get(Elements::class);
    $this->read = fn(Entry $entry, HyperField $field, ?array $fields = null): mixed => ($this->tools)()->get('entries', id: $entry->id, fields: $fields ?? [$field->handle])['element'][$field->handle] ?? null;
    $this->write = fn(Entry $entry, HyperField $field, mixed $value): array => ($this->tools)()->update('entries', id: $entry->id, fields: [$field->handle => $value]);
    $this->schema = fn(Entry $entry, HyperField $field): array => ($this->tools)()->fieldSchema('entries', id: $entry->id)['schema']['properties'][$field->handle];
    $this->saved = fn(Entry $entry, HyperField $field) => Entry::find()->id($entry->id)->status(null)->one()->getFieldValue($field->handle);
});

afterEach(function() {
    Craft::$app->getUser()->setIdentity($this->identity ?? null);

    if (isset($this->originalPermissions)) {
        Craft::$app->set('userPermissions', $this->originalPermissions);
    }
});

it('implements Craft’s MCP field interfaces', function() {
    expect(new HyperField())
        ->toBeInstanceOf(McpOutputFieldInterface::class)
        ->toBeInstanceOf(InputSchemaFieldInterface::class);
});

it('reads links with their destination, text and attributes', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $target = F::plainEntry($section, 'Pricing');
    $owner = F::entryWithLinkPayloads($section, [
        [...F::urlLinkPayload('https://example.test/docs', 'Docs'), 'classes' => 'button', 'customAttributes' => [['attribute' => 'data-track', 'value' => 'docs']]],
        F::entryLinkPayload($target, 'See pricing'),
    ], 'MCP reader');

    $links = ($this->read)($owner, $field);

    expect($links)->toHaveCount(2)
        ->and($links[0])->toMatchArray([
            'linkTypeHandle' => 'url',
            'linkValue' => 'https://example.test/docs',
            'linkText' => 'Docs',
            'classes' => 'button',
            'customAttributes' => [['attribute' => 'data-track', 'value' => 'docs']],
            'url' => 'https://example.test/docs',
            'text' => 'Docs',
        ])
        ->and($links[0]['uid'])->toBeString()
        ->and($links[1])->toMatchArray([
            'linkTypeHandle' => 'entry',
            'linkValue' => $target->id,
            'linkText' => 'See pricing',
            'url' => $target->getUrl(),
        ])
        // A requested field expands linked elements, as Craft does for relation fields.
        ->and($links[1]['element'])->toMatchArray(['type' => Entry::class, 'id' => $target->id, 'status' => 'live']);

    // Reading every field keeps the element reference but leaves the element itself out.
    $all = ($this->tools)()->get('entries', id: $owner->id)['element'][$field->handle];

    expect($all[1])->not->toHaveKey('element')
        ->and($all[1]['linkValue'])->toBe($target->id);
});

it('includes links to disabled destinations for editors', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $target = F::plainEntry($section, 'Draft page');
    $target->enabled = false;
    expect(Craft::$app->getElements()->saveElement($target))->toBeTrue();
    $owner = F::entryWithLinkPayloads($section, [F::entryLinkPayload($target)], 'Disabled target owner');

    $links = ($this->read)($owner, $field);

    // The live URL is empty, while the reference and element status stay visible.
    expect($links[0])->not->toHaveKey('url')
        ->and($links[0]['linkValue'])->toBe($target->id)
        ->and($links[0]['element'])->toMatchArray(['id' => $target->id, 'enabled' => false]);
});

it('leaves out links to elements the user can’t view', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $private = F::entrySection();
    $hidden = F::plainEntry($private, 'Private page');
    $visible = F::plainEntry($section, 'Public page');
    $owner = F::entryWithLinkPayloads($section, [
        F::urlLinkPayload('https://example.test/open', 'Open'),
        F::entryLinkPayload($hidden, 'Hidden'),
        F::entryLinkPayload($visible, 'Visible'),
    ], 'Permission owner');

    // Craft caches its permission tree, so newly created sections need a fresh one.
    $this->originalPermissions = Craft::$app->userPermissions;
    Craft::$app->set('userPermissions', new UserPermissions());
    $handle = F::handle('hyperMcpEditor');
    $user = new User(['username' => $handle, 'email' => $handle . '@example.test', 'pending' => false]);
    expect(Craft::$app->getElements()->saveElement($user))->toBeTrue();
    Craft::$app->userPermissions->saveUserPermissions($user->id, [
        'accessCp',
        'editSite:' . Craft::$app->getSites()->getPrimarySite()->uid,
        'viewEntries:' . $section->uid,
        'viewPeerEntries:' . $section->uid,
    ]);
    Craft::$app->getUser()->setIdentity(User::find()->id($user->id)->status(null)->one());

    foreach ([[$field->handle], null] as $fields) {
        $links = ($this->tools)()->get('entries', id: $owner->id, fields: $fields)['element'][$field->handle];

        expect(array_column($links, 'linkText'))->toBe(['Open', 'Visible'])
            ->and(array_column($links, 'linkValue'))->not->toContain($hidden->id);
    }
});

it('writes back a value it read without changing the links', function() {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $target = F::plainEntry($section, 'Round trip target');
    $owner = F::entryWithLinkPayloads($section, [
        F::urlLinkPayload('https://example.test/first', 'First'),
        F::entryLinkPayload($target, 'Second'),
    ], 'Round trip owner');
    $stored = ($this->saved)($owner, $field)->serializeValues();
    $read = ($this->read)($owner, $field);

    ($this->write)($owner, $field, $read);

    expect(($this->saved)($owner, $field)->serializeValues())->toBe($stored)
        ->and(($this->read)($owner, $field))->toBe($read);
});

it('writes each kind of link through elements_update', function() {
    $field = F::hyperField([
        'multipleLinks' => true,
        'linkTypes' => [Url::class, EntryLink::class, Email::class, SiteLink::class, Passive::class, Embed::class],
    ]);
    $section = F::entrySection($field);
    $target = F::plainEntry($section, 'Written target');
    $owner = F::plainEntry($section, 'Written owner');
    $site = Craft::$app->getSites()->getPrimarySite();

    $result = ($this->write)($owner, $field, [
        [
            'linkTypeHandle' => 'url',
            'linkValue' => 'https://example.test/new',
            'linkText' => 'New page',
            'linkTitle' => 'Read the new page',
            'classes' => 'button',
            'customAttributes' => [['attribute' => 'data-track', 'value' => 'new']],
        ],
        ['linkTypeHandle' => 'entry', 'linkValue' => $target->id, 'linkSiteId' => $site->id],
        ['linkTypeHandle' => 'email', 'linkValue' => 'hello@example.test'],
        ['linkTypeHandle' => 'site', 'linkValue' => $site->uid],
        ['linkTypeHandle' => 'passive', 'linkText' => 'Just text'],
        ['linkTypeHandle' => 'embed', 'linkValue' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    ]);
    $links = ($this->saved)($owner, $field)->getLinks();

    expect(array_map(fn($link) => $link::class, $links))->toBe([Url::class, EntryLink::class, Email::class, SiteLink::class, Passive::class, Embed::class])
        ->and($links[0]->getUrl())->toBe('https://example.test/new')
        ->and($links[0]->getClasses())->toBe('button')
        ->and((string)$links[0]->getLink())->toContain('title="Read the new page"')->toContain('data-track="new"')
        ->and($links[1]->getElement()?->id)->toBe($target->id)
        ->and($links[1]->linkSiteId)->toBe($site->id)
        ->and($links[2]->getUrl())->toBe('mailto:hello@example.test')
        ->and($links[3]->getUrl())->toBe($site->getBaseUrl())
        ->and($links[4]->getText())->toBe('Just text')
        ->and($links[5]->linkValue)->toBe(['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'])
        // The save result serializes the field the same way a read does.
        ->and(array_column($result['element'][$field->handle], 'linkTypeHandle'))->toBe(['url', 'entry', 'email', 'site', 'passive', 'embed']);
});

it('writes a single link to a single-link field', function() {
    $field = F::hyperField();
    $section = F::entrySection($field);
    $owner = F::entryWithLinkPayloads($section, [F::urlLinkPayload('https://example.test/old', 'Old')], 'Single link owner');

    ($this->write)($owner, $field, [['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/replaced', 'linkText' => 'Replaced']]);

    $links = ($this->saved)($owner, $field);

    expect($links)->toHaveCount(1)
        ->and($links->getUrl())->toBe('https://example.test/replaced')
        ->and($links->getText())->toBe('Replaced');
});

it('clears the field with an empty list or null', function(?array $value) {
    $field = F::hyperField(['multipleLinks' => true]);
    $section = F::entrySection($field);
    $owner = F::entryWithLinkPayloads($section, [F::urlLinkPayload('https://example.test/remove', 'Remove')], 'Cleared owner');

    ($this->write)($owner, $field, $value);

    expect(($this->saved)($owner, $field)->getLinks())->toBe([]);
})->with([
    'empty list' => [[]],
    'null' => [null],
]);

it('rejects links the field doesn’t accept', function(array $value) {
    $field = F::hyperField();
    $section = F::entrySection($field);
    $owner = F::entryWithLinkPayloads($section, [F::urlLinkPayload('https://example.test/kept', 'Kept')], 'Rejected owner');

    try {
        ($this->write)($owner, $field, $value);
        $this->fail('The invalid value was accepted.');
    } catch (ToolCallException $e) {
        expect($e->getMessage())->toContain('Invalid fields');
    }

    expect(($this->saved)($owner, $field)->getUrl())->toBe('https://example.test/kept');
})->with([
    'unknown link type' => [[['linkTypeHandle' => 'category', 'linkValue' => 1]]],
    'missing link type' => [[['linkValue' => 'https://example.test/untyped']]],
    'element link with a URL' => [[['linkTypeHandle' => 'entry', 'linkValue' => 'https://example.test/not-an-id']]],
    'attribute outside the layout' => [[['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/suffix', 'urlSuffix' => '#top']]],
    'site for a non-element link' => [[['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/site', 'linkSiteId' => 1]]],
    'unknown key' => [[['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/key', 'href' => '/other']]],
    'too many links' => [[
        ['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/one'],
        ['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/two'],
    ]],
]);

it('reports validation errors from saving the entry', function() {
    $field = F::hyperField();
    $section = F::entrySection($field);
    $owner = F::plainEntry($section, 'Invalid URL owner');

    ($this->write)($owner, $field, [['linkTypeHandle' => 'url', 'linkValue' => 'javascript:alert(1)']]);
})->throws(ToolCallException::class);

it('describes only the enabled link types', function() {
    $field = F::hyperFieldWithLinkTypes([
        F::linkTypeConfig(Url::class),
        F::linkTypeConfig(EntryLink::class, false),
        F::linkTypeConfig(Passive::class),
    ], ['multipleLinks' => true]);
    $owner = F::plainEntry(F::entrySection($field), 'Schema owner');

    $schema = ($this->schema)($owner, $field);
    $types = $schema['items']['properties']['linkTypeHandle'];

    expect($schema['type'])->toContain('array')
        ->and($types['enum'])->toBe(['url', 'passive'])
        ->and($types['description'])->toContain('`url` (')
        ->and($schema)->not->toHaveKey('maxItems');
});

it('writes custom fields in a link type’s layout', function() {
    $caption = new PlainText(['name' => 'Caption', 'handle' => F::handle('hyperMcpCaption')]);
    expect(Craft::$app->getFields()->saveField($caption))->toBeTrue();
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($caption)]);
    $url->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);
    $owner = F::plainEntry(F::entrySection($field), 'Caption owner');

    expect(($this->schema)($owner, $field)['items']['properties']['fields']['properties'][$caption->handle]['title'])->toBe('Caption');

    ($this->write)($owner, $field, [['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/caption', 'fields' => [$caption->handle => 'Hello']]]);

    expect(($this->saved)($owner, $field)->first()->getFieldValue($caption->handle))->toBe('Hello')
        ->and(($this->read)($owner, $field)[0]['fields'])->toBe([$caption->handle => 'Hello']);

    expect(fn() => ($this->write)($owner, $field, [['linkTypeHandle' => 'url', 'linkValue' => 'https://example.test/caption', 'fields' => ['unknownField' => 'Nope']]]))
        ->toThrow(ToolCallException::class, 'Invalid fields');
});

it('leaves out link types whose custom fields MCP can’t write', function() {
    ['matrix' => $matrix] = F::matrixFieldWithHyper();
    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($matrix)]);
    $url->setFieldLayout($layout);
    $field = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url), F::linkTypeConfig(Passive::class)], ['multipleLinks' => true]);
    $owner = F::plainEntry(F::entrySection($field), 'Matrix link owner');

    $schema = ($this->schema)($owner, $field);

    expect($schema['items']['properties']['linkTypeHandle']['enum'])->toBe(['passive'])
        ->and($schema['description'])->toContain('`url`');
});

it('declares the field without Craft’s MCP interfaces on earlier Craft versions', function(array $hidden) {
    $empty = tempnam(sys_get_temp_dir(), 'hyper-mcp');
    file_put_contents($empty, "<?php\n");
    $script = tempnam(sys_get_temp_dir(), 'hyper-mcp');
    $map = var_export(array_fill_keys($hidden, $empty), true);
    $autoload = Craft::getAlias('@vendor/autoload.php');

    // A fresh process stands in for an older Craft, where these classes don't exist.
    file_put_contents($script, <<<PHP
<?php
\$loader = require '{$autoload}';
\$loader->addClassMap({$map});
\$field = new ReflectionClass(verbb\hyper\\fields\HyperField::class);
echo json_encode([
    'output' => \$field->implementsInterface(verbb\hyper\integrations\McpOutputFieldInterface::class),
    'input' => \$field->implementsInterface(verbb\hyper\integrations\McpInputSchemaFieldInterface::class),
    'craftOutput' => in_array('craft\\\\base\\\\McpOutputFieldInterface', \$field->getInterfaceNames(), true),
    'craftInput' => in_array('craft\\\\base\\\\InputSchemaFieldInterface', \$field->getInterfaceNames(), true),
]);
PHP);

    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $code);
    @unlink($empty);
    @unlink($script);

    expect($code)->toBe(0, implode("\n", $output))
        ->and(json_decode(implode('', $output), true))->toBe([
            'output' => true,
            'input' => true,
            'craftOutput' => !in_array(McpOutputFieldInterface::class, $hidden, true),
            'craftInput' => !in_array(InputSchemaFieldInterface::class, $hidden, true),
        ]);
})->with([
    'Craft 5.11' => [[McpOutputFieldInterface::class, InputSchemaFieldInterface::class, 'craft\\mcp\\McpOutputContext']],
    'Craft 5.12.0' => [[McpOutputFieldInterface::class, 'craft\\mcp\\McpOutputContext']],
]);
