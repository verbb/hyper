<?php

use benf\neo\controllers\Input as NeoInput;
use benf\neo\elements\Block;
use benf\neo\Field as NeoField;
use benf\neo\helpers\Memoize;
use benf\neo\models\BlockType;
use benf\neo\Plugin as Neo;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\web\View;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\links\Url;

function neoInLinksFixture(): array
{
    $fields = Craft::$app->getFields();
    $text = new PlainText(['name' => 'Neo text', 'handle' => F::handle('neoText')]);
    expect($fields->saveField($text))->toBeTrue();

    $blockLayout = new FieldLayout(['type' => Block::class]);
    $blockLayout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $blockLayout, 'elements' => [new CustomField($text)]])]);
    $blockType = new BlockType(['name' => 'Text', 'handle' => F::handle('text'), 'sortOrder' => 1]);
    $blockType->setFieldLayout($blockLayout);
    $neo = new NeoField(['name' => 'Blocks', 'handle' => F::handle('blocks')]);
    $neo->setBlockTypes([$blockType]);
    expect($fields->saveField($neo))->toBeTrue();
    unset(Memoize::$blockTypesByFieldId[$neo->id]);

    $url = new Url();
    $layout = Url::getDefaultFieldLayout();
    $tab = $layout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($fields->getFieldById($neo->id))]);
    $url->setFieldLayout($layout);
    $hyper = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);
    $owner = F::plainEntry(F::entrySection($hyper), 'Neo in links owner', [
        $hyper->handle => [F::urlLinkPayload('https://example.test/neo-in-links')],
    ]);

    return [
        'hyper' => $hyper,
        'neo' => $neo,
        'blockType' => Neo::$plugin->blockTypes->getByFieldId($neo->id)[0],
        'text' => $text,
        'owner' => $owner,
    ];
}

/** Posts the request Hyper's Neo input sends when an editor clicks a block type button: no owner. */
function neoInLinksRenderBlock(array $fixture, User $user): array
{
    // Neo's block template reads `currentUser`, which Twig resolves once per environment.
    // Render with a fresh one so it sees this request's user, then restore the shared one.
    $view = Craft::$app->getView();
    $mode = $view->getTemplateMode();
    $view->setTemplateMode(View::TEMPLATE_MODE_CP);
    $twig = $view->getTwig();
    $view->setTwig($view->createTwig());

    try {
        $response = CpActionRequest::run('render-blocks', $user, [
            'fieldId' => $fixture['neo']->id,
            'siteId' => $fixture['owner']->siteId,
            'namespace' => "fields[{$fixture['hyper']->handle}][hyperData][row][fields][{$fixture['neo']->handle}][blocks]",
            'blocks' => [['type' => $fixture['blockType']->id, 'level' => 1, 'enabled' => 1, 'collapsed' => 0, 'ownerId' => null]],
        ], controllerClass: NeoInput::class);
    } finally {
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);
        $view->setTwig($twig);
        $view->setTemplateMode($mode);
    }

    expect($response->data['blocks'] ?? null)->toHaveCount(1);

    return $response->data['blocks'][0];
}

/** Mirrors the link JSON Hyper posts once the editor fills in the new block. */
function neoInLinksPostBlock(array $fixture, Entry $element, string $uuid, string $value): void
{
    $element->setFieldValue($fixture['hyper']->handle, [[
        ...F::urlLinkPayload('https://example.test/neo-in-links'),
        'fields' => [$fixture['neo']->handle => [
            'sortOrder' => [$uuid],
            'blocks' => ['uid:' . $uuid => [
                'type' => $fixture['blockType']->handle,
                'level' => 1,
                'enabled' => true,
                'fields' => [$fixture['text']->handle => $value],
            ]],
        ]],
    ]]);
}

it('renders Neo inputs inside links with Hyper\'s Neo input', function() {
    $fixture = neoInLinksFixture();
    $admin = User::find()->admin()->one();
    $owner = $fixture['owner'];
    $context = Craft::$app->getSecurity()->hashData(Json::encode([
        'userId' => $admin->id, 'fieldId' => $fixture['hyper']->id, 'siteId' => $owner->siteId,
        'ownerId' => $owner->id, 'expires' => time() + 3600,
    ]));
    $response = CpActionRequest::run('create-links', $admin, [
        'fieldId' => $fixture['hyper']->id, 'siteId' => $owner->siteId, 'elementId' => $owner->id, 'inputContext' => $context,
        'handle' => 'url', 'mode' => 'seed', 'seeds' => [['linkValue' => 'https://example.test/neo-in-links']],
    ]);

    // Neo's own input would treat the entry being edited as the owner of the link's blocks.
    expect($response->data['blocks'] ?? null)->toHaveCount(1)
        ->and($response->data['blocks'][0]['js'])->toContain('Craft.Hyper.NeoInput({')
        ->not->toContain('Neo.createInput(');
});

it('saves a Neo block added inside a link', function() {
    $fixture = neoInLinksFixture();
    $admin = User::find()->admin()->one();
    $owner = Entry::find()->id($fixture['owner']->id)->one();
    $draft = CpActionRequest::asUser($admin, fn() => Craft::$app->getDrafts()->createDraft($owner, $admin->id, provisional: true));

    // Hyper's Neo input renders new blocks without an owner, so Neo doesn't save them
    // as draft elements of the entry and the posted row stays part of the link.
    $block = neoInLinksRenderBlock($fixture, $admin);
    expect((string)$block['id'])->toStartWith('new')
        ->and(Db::idByUid(Table::ELEMENTS, $block['uuid']))->toBeNull();

    neoInLinksPostBlock($fixture, $draft, $block['uuid'], 'Added in a link');
    expect(CpActionRequest::asUser($admin, fn() => Craft::$app->getElements()->saveElement($draft)))->toBeTrue();

    $draft = Entry::find()->id($draft->id)->provisionalDrafts()->status(null)->one();
    expect(CpActionRequest::asUser($admin, fn() => Craft::$app->getDrafts()->applyDraft($draft)))->toBeInstanceOf(Entry::class);

    $link = Entry::find()->id($fixture['owner']->id)->one()->getFieldValue($fixture['hyper']->handle)->first();
    $blocks = $link->getFieldValue($fixture['neo']->handle)->all();
    expect($blocks)->toHaveCount(1)
        ->and($blocks[0]->uid)->toBe($block['uuid'])
        ->and($blocks[0]->getFieldValue($fixture['text']->handle))->toBe('Added in a link');
});
