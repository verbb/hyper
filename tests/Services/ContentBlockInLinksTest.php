<?php

use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\conditions\ElementCondition;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fields\ContentBlock as ContentBlockField;
use craft\fields\Lightswitch;
use craft\fields\PlainText;
use craft\fields\conditions\LightswitchFieldConditionRule;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use Tests\Support\CpActionRequest;
use Tests\Support\Fixtures\HyperFixtureFactory as F;
use verbb\hyper\links\Url;
use yii\web\ForbiddenHttpException;

/** A link type whose layout holds a Content Block with a field shown only while a lightswitch is on. */
function contentBlockInLinksFixture(): array
{
    $fields = Craft::$app->getFields();
    $toggle = new Lightswitch(['name' => 'Block toggle', 'handle' => F::handle('blockToggle')]);
    $secret = new PlainText(['name' => 'Block secret', 'handle' => F::handle('blockSecret')]);
    expect($fields->saveField($toggle))->toBeTrue()
        ->and($fields->saveField($secret))->toBeTrue();

    $layout = new FieldLayout(['type' => ContentBlockElement::class]);
    $secretElement = new CustomField($secret, ['uid' => StringHelper::UUID()]);
    $secretElement->setElementCondition([
        'class' => ElementCondition::class,
        'elementType' => ContentBlockElement::class,
        'conditionRules' => [['class' => LightswitchFieldConditionRule::class, 'fieldUid' => $toggle->uid, 'value' => true]],
    ]);
    $layout->setTabs([new FieldLayoutTab([
        'name' => 'Content',
        'uid' => StringHelper::UUID(),
        'layout' => $layout,
        'elements' => [new CustomField($toggle, ['uid' => StringHelper::UUID()]), $secretElement],
    ])]);
    $block = new ContentBlockField(['name' => 'Link block', 'handle' => F::handle('linkBlock')]);
    $block->setFieldLayout($layout);
    expect($fields->saveField($block))->toBeTrue();
    $block = $fields->getFieldById($block->id);

    $url = new Url();
    $linkLayout = Url::getDefaultFieldLayout();
    $tab = $linkLayout->getTabs()[0];
    $tab->setElements([...$tab->getElements(), new CustomField($block, ['uid' => StringHelper::UUID()])]);
    $url->setFieldLayout($linkLayout);
    $hyper = F::hyperFieldWithLinkTypes([F::linkTypeConfig($url)]);
    $owner = F::plainEntry(F::entrySection($hyper), 'Content Block in links owner', [
        $hyper->handle => [F::urlLinkPayload('https://example.test/content-block-in-links')],
    ]);
    $admin = User::find()->admin()->one();
    $context = Craft::$app->getSecurity()->hashData(Json::encode([
        'userId' => $admin->id, 'fieldId' => $hyper->id, 'siteId' => $owner->siteId,
        'ownerId' => $owner->id, 'expires' => time() + 3600,
    ]));

    return [
        'hyper' => $hyper,
        'block' => $block,
        'toggle' => $toggle,
        'secret' => $secret,
        'secretUid' => $block->getFieldLayout()->getTabs()[0]->getElements()[1]->uid,
        'owner' => $owner,
        'admin' => $admin,
        'context' => ['hyperFieldId' => $hyper->id, 'siteId' => $owner->siteId, 'elementId' => $owner->id, 'inputContext' => $context],
    ];
}

/** Returns the rendered HTML (or `false` when hidden) for each conditional element in a layout refresh. */
function contentBlockInLinksElements(array $data): array
{
    return array_column(array_merge(...array_column($data['missingElements'], 'elements')), 'html', 'uid');
}

it('renders Content Blocks inside links with Hyper\'s Content Block editor', function() {
    $f = contentBlockInLinksFixture();
    $body = ['fieldId' => $f['hyper']->id] + $f['context'];
    unset($body['hyperFieldId']);
    $response = CpActionRequest::run('create-links', $f['admin'], $body + [
        'handle' => 'url', 'mode' => 'seed', 'seeds' => [['linkValue' => 'https://example.test/content-block-in-links']],
    ]);

    // Craft's editor posts the block's empty element ID to `elements/update-field-layout`, which fails.
    expect($response->data['blocks'] ?? null)->toHaveCount(1)
        ->and($response->data['blocks'][0]['js'])->toContain('new Craft.Hyper.ContentBlockEditor(')
        ->not->toContain('new Craft.ContentBlockEditor(');

    // Link fields revealed by a link layout condition use the same editor.
    $refresh = CpActionRequest::run('link-field-layout', $f['admin'], ['fieldId' => $f['hyper']->id] + $f['context'] + [
        'namespace' => 'fields[hyperData][row]',
        'data' => F::urlLinkPayload('https://example.test/content-block-in-links'),
    ]);
    expect($refresh->data['bodyHtml'])->toContain('new Craft.Hyper.ContentBlockEditor(')
        ->not->toContain('new Craft.ContentBlockEditor(');
});

it('refreshes conditional fields of a Content Block inside a link', function() {
    $f = contentBlockInLinksFixture();
    $namespace = "fields[hyperData][row][fields][{$f['block']->handle}]";
    $refresh = fn(bool $on, string $value = '') => CpActionRequest::run('content-block-field-layout', $f['admin'], $f['context'] + [
        'fieldId' => $f['block']->id,
        'namespace' => $namespace,
        'blockData' => ['fields' => [$f['toggle']->handle => $on ? '1' : '', $f['secret']->handle => $value]],
    ])->data;

    $hidden = $refresh(false, 'Kept while hidden');
    expect(contentBlockInLinksElements($hidden)[$f['secretUid']])->toBeFalse();

    $shown = $refresh(true, 'Shown in a link');
    expect(contentBlockInLinksElements($shown)[$f['secretUid']])->toBeString()
        ->toContain('Shown in a link')
        ->toContain($namespace . '[fields][' . $f['secret']->handle . ']');
});

it('refreshes only Content Block fields that belong to the Hyper field\'s link layouts', function() {
    $f = contentBlockInLinksFixture();
    $other = new ContentBlockField(['name' => 'Other block', 'handle' => F::handle('otherBlock')]);
    $other->setFieldLayout(new FieldLayout(['type' => ContentBlockElement::class]));
    expect(Craft::$app->getFields()->saveField($other))->toBeTrue();

    foreach ([$other->id, $f['toggle']->id] as $fieldId) {
        expect(fn() => CpActionRequest::run('content-block-field-layout', $f['admin'], $f['context'] + [
            'fieldId' => $fieldId, 'namespace' => 'fields[hyperData][row][fields][block]',
        ]))->toThrow(ForbiddenHttpException::class, 'Content Block field is not part of this Hyper input.');
    }
});
