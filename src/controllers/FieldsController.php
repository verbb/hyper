<?php
namespace verbb\hyper\controllers;

use verbb\hyper\Hyper;
use verbb\hyper\fields\HyperField;
use verbb\hyper\helpers\CpInputContext;
use verbb\hyper\helpers\Fields;
use verbb\hyper\helpers\LinkLayout;
use verbb\hyper\links\Embed;
use verbb\hyper\links\MissingLink;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry;
use craft\fields\ContentBlock;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\web\Controller;
use craft\web\Response as CraftResponse;

use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class FieldsController extends Controller
{
    // Public Methods
    // =========================================================================

    public function actionLayoutDesigner(): Response
    {
        // Field layout designer is an admin / field-settings surface.
        $this->requireAdmin();
        $this->requireCpRequest();

        $view = Craft::$app->getView();

        $fieldLayoutUid = $this->request->getParam('layoutUid');
        $fieldIds = $this->request->getParam('fieldIds');
        $type = $this->request->getParam('type');
        $layoutConfig = $this->request->getParam('layout', []);

        $fieldLayout = $type::getDefaultFieldLayout();

        if ($fieldLayoutUid) {
            if ($existingFieldLayout = Craft::$app->getFields()->getLayoutByUid($fieldLayoutUid)) {
                $fieldLayout = $existingFieldLayout;
            }
        }

        // Prep the field layout from post - we could be editing an unsaved field layout
        if ($layoutConfig) {
            $layoutConfig = Json::decode($layoutConfig);
            $layoutConfig['type'] = $type;

            if ($newLayout = FieldLayout::createFromConfig($layoutConfig)) {
                $fieldLayout = $newLayout;
            }
        }

        // Fetch the available custom fields for the layout - we want to add some exceptions
        $availableCustomFields = $fieldLayout->getAvailableCustomFields();

        // Remove _this_ field - things could get hairy
        if ($fieldIds) {
            foreach ($availableCustomFields as $i => $groupFields) {
                foreach ($groupFields as $j => $fields) {
                    if (in_array($fields->getField()->id, $fieldIds)) {
                        unset($availableCustomFields[$i][$j]);
                    }
                }
            }
        }

        // Render the HTML for the FLD to send back to Vue
        $html = Fields::fieldLayoutDesignerHtml($fieldLayout, [
            // Ensure to namespace the FLD so it's unique. Important when used in Matrix blocks
            // as under normal Hyper field circumstances, you edit one FLD at a time.
            // 'id' => str_replace('type-', '', $blockHandle) . 'fld' . mt_rand(),
            'id' => 'fld' . mt_rand(),
            'availableCustomFields' => $availableCustomFields,
        ]);

        $headHtml = $view->getHeadHtml();
        $footHtml = $view->getBodyHtml();

        return $this->asJson([
            'html' => $html,
            'headHtml' => $headHtml,
            'footHtml' => $footHtml,
        ]);
    }

    public function actionCreateMatrixEntry()
    {
        [$entry, $field] = $this->_matrixEntryFromRequest();
        $namespace = $this->request->getRequiredBodyParam('namespace');

        $view = $this->getView();
        $entries = [];

        $html = $view->namespaceInputs(fn() => $view->renderTemplate('_components/fieldtypes/Matrix/block.twig', [
            'name' => $field->handle,
            'entryTypes' => $field->getEntryTypesForField($entries, null),
            'entry' => $entry,
            'isFresh' => true,
        ]), $namespace);

        return $this->asJson([
            'blockHtml' => $html,
            'headHtml' => $view->getHeadHtml(),
            'bodyHtml' => $view->getBodyHtml(),
        ]);
    }

    public function actionMatrixFieldLayout(): Response
    {
        [$entry] = $this->_matrixEntryFromRequest();

        return $this->_fieldLayoutResponse($entry);
    }

    public function actionContentBlockFieldLayout(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();

        $hyperFieldId = (int)$this->request->getRequiredBodyParam('hyperFieldId');
        $this->_requireOwnerElementAccess($hyperFieldId);

        // Content Blocks inside a link aren't saved as elements, so Craft's own refresh
        // (`elements/update-field-layout`) has no block to load. Rebuild it from the posted values.
        $fieldId = (int)$this->request->getRequiredBodyParam('fieldId');
        $hyperField = Craft::$app->getFields()->getFieldById($hyperFieldId);
        $field = null;

        if ($hyperField instanceof HyperField) {
            foreach ($hyperField->getLinkTypes() as $linkType) {
                // Include disabled types, whose saved links still render their Content Block fields.
                $layoutField = $linkType instanceof MissingLink ? null : $linkType->getFieldLayout()?->getFieldById($fieldId);

                if ($layoutField instanceof ContentBlock) {
                    $field = $layoutField;

                    break;
                }
            }
        }

        if (!$field) {
            throw new ForbiddenHttpException('Content Block field is not part of this Hyper input.');
        }

        $block = new ContentBlockElement([
            'fieldId' => $field->id,
            'siteId' => (int)$this->request->getRequiredBodyParam('siteId'),
        ]);

        $blockData = $this->request->getBodyParam('blockData');

        if (is_array($blockData) && is_array($blockData['fields'] ?? null)) {
            $handles = array_map(static fn($customField) => $customField->handle, $block->getFieldLayout()->getCustomFields());
            $block->setFieldValues(array_intersect_key($blockData['fields'], array_flip($handles)));
            CpInputContext::assertVisibleSelections($block);
        }

        return $this->_fieldLayoutResponse($block);
    }

    public function actionCreateLinks(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $owner = $this->_requireOwnerElementAccess();

        $fieldId = $this->request->getRequiredBodyParam('fieldId');
        $handle = (string)$this->request->getRequiredBodyParam('handle');
        $mode = (string)$this->request->getBodyParam('mode', 'elements');
        $siteId = (int)($this->request->getParam('siteId') ?: Craft::$app->getSites()->getCurrentSite()->id);

        $field = Craft::$app->getFields()->getFieldById((int)$fieldId);

        if (!($field instanceof HyperField)) {
            throw new NotFoundHttpException('Field not found.');
        }

        // Relation/element inputs resolve their target site from the current site.
        if ($site = Craft::$app->getSites()->getSiteById($siteId)) {
            Craft::$app->getSites()->setCurrentSite($site);
        }

        // Map the posted selection into hydration seeds for HyperField::getHydratedLinkBlocks().
        $seeds = [];
        $requireBulkSupport = true;

        if ($mode === 'seed') {
            // Full serialized payloads (clipboard paste) — any enabled type.
            $requireBulkSupport = false;

            foreach ((array)$this->request->getBodyParam('seeds', []) as $seed) {
                if (is_array($seed)) {
                    $seeds[] = $seed;
                }
            }
        } elseif ($mode === 'elements') {
            foreach ((array)$this->request->getBodyParam('elements', []) as $element) {
                $elementId = is_array($element) ? ($element['id'] ?? null) : $element;

                if (!$elementId) {
                    continue;
                }

                $seeds[] = [
                    'linkValue' => (int)$elementId,
                    'linkSiteId' => (int)((is_array($element) ? ($element['siteId'] ?? null) : null) ?: $siteId),
                ];
            }
        } else {
            $values = $this->request->getBodyParam('values', []);

            // Accept a raw textarea blob (one value per line) or a pre-split array.
            if (is_string($values)) {
                $values = preg_split('/\r\n|\r|\n/', $values) ?: [];
            }

            foreach ((array)$values as $value) {
                $value = trim((string)$value);

                if ($value === '') {
                    continue;
                }

                $seeds[] = ['linkValue' => $value];
            }
        }

        $view = $this->getView();
        // Pickers in the new blocks need the owner for dynamic selectable conditions.
        $blocks = $field->getHydratedLinkBlocks($handle, $seeds, $owner, $requireBulkSupport);

        return $this->asJson([
            'blocks' => $blocks,
            'headHtml' => $view->getHeadHtml(),
            'bodyHtml' => $view->getBodyHtml(),
        ]);
    }

    public function actionBulkElementSelect(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();

        $owner = $this->_requireOwnerElementAccess();

        $fieldId = $this->request->getRequiredParam('fieldId');
        $handle = (string)$this->request->getRequiredParam('handle');
        $limit = $this->request->getParam('limit');
        $limit = ($limit === null || $limit === '') ? null : (int)$limit;
        $siteId = (int)($this->request->getParam('siteId') ?: Craft::$app->getSites()->getCurrentSite()->id);

        $field = Craft::$app->getFields()->getFieldById((int)$fieldId);

        if (!($field instanceof HyperField)) {
            throw new NotFoundHttpException('Field not found.');
        }

        // Relation/element pickers resolve their target site from the current site.
        if ($site = Craft::$app->getSites()->getSiteById($siteId)) {
            Craft::$app->getSites()->setCurrentSite($site);
        }

        $view = $this->getView();
        $html = $field->getBulkElementSelectHtml($handle, $limit, $owner);

        return $this->asJson([
            'html' => $html,
            'headHtml' => $view->getHeadHtml(),
            'bodyHtml' => $view->getBodyHtml(),
        ]);
    }

    public function actionInputSettings(): Response
    {
        $this->requireCpRequest();

        $this->_requireOwnerElementAccess();

        $fieldId = $this->request->getRequiredParam('fieldId');
        $data = $this->request->getRequiredParam('data');
        $field = Craft::$app->getFields()->getFieldById($fieldId);

        if (is_string($data) && Json::isJsonObject($data)) {
            $data = Json::decode($data);
        }

        if (!($field instanceof HyperField)) {
            throw new NotFoundHttpException('Field not found.');
        }

        $linkType = $field->getLinkTypeByHandle($data['handle']);

        if (!$linkType) {
            throw new NotFoundHttpException('Link type not found.');
        }

        $fieldLayout = $linkType->getFieldLayout();

        if (!$fieldLayout) {
            throw new NotFoundHttpException('Field Layout not found.');
        }

        // Update the content on the link, passed from the field UI
        $linkType->setAttributes($data, false);
        CpInputContext::assertVisibleSelections($linkType);

        // Advanced-tab relation fields (e.g. Entries) resolve site from the Link element /
        // current site. Stamp the owner entry's site so pickers are not stuck on the primary site.
        $siteId = (int)($this->request->getParam('siteId') ?: Craft::$app->getSites()->getCurrentSite()->id);
        $linkType->siteId = $siteId;

        if ($site = Craft::$app->getSites()->getSiteById($siteId)) {
            Craft::$app->getSites()->setCurrentSite($site);
        }

        // Remove the first tab (already shown in the main field UI)
        $layoutTabs = $fieldLayout->getTabs();
        array_shift($layoutTabs);
        $fieldLayout->setTabs($layoutTabs);

        // Use `prepareScreen` so that the rendered tabs/form have proper namespacing setup
        // which is important for field's JS
        return $this->asCpScreen()
            ->action('hyper/fields/input-settings-save')
            ->prepareScreen(function(CraftResponse $response) use ($fieldLayout, $linkType) {
                $form = $fieldLayout->createForm($linkType);

                $response
                    ->tabs($form->getTabMenu())
                    ->contentHtml($form->render());
            });
    }

    public function actionInputSettingsSave(): Response
    {
        $this->requireCpRequest();

        $this->_requireOwnerElementAccess();

        $variables = $this->request->post();
        unset($variables['action']);

        return $this->asSuccess(null, $variables);
    }

    public function actionLinkFieldLayout(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $this->_requireOwnerElementAccess();
        $field = Craft::$app->getFields()->getFieldById((int)$this->request->getRequiredBodyParam('fieldId'));
        $data = $this->request->getRequiredBodyParam('data');
        $handle = is_array($data) ? ($data['handle'] ?? '') : '';

        // Saved links of a disabled type still render, so their conditional fields must refresh too.
        $linkType = $field instanceof HyperField ? $field->getLinkTypeByHandle($handle) : null;

        if (!$linkType || $linkType instanceof MissingLink) {
            throw new NotFoundHttpException('Link type not found.');
        }

        $siteId = (int)$this->request->getRequiredBodyParam('siteId');
        Craft::$app->getSites()->setCurrentSite($siteId);
        $ownerId = (int)$this->request->getBodyParam('elementId');
        $owner = $ownerId ? Craft::$app->getElements()->getElementById($ownerId, null, $siteId) : null;
        $link = $field->normalizeValue([$data], $owner)->getLinks()[0];
        $link->siteId = $siteId;
        $link->id = random_int(1, 2147483647);
        // Refreshing an existing link mustn't reject selections its owner already stores. The owner's
        // layout instance carries any handle override, which the stored value is read through.
        $layoutField = $owner?->getFieldLayout()?->getFieldById($field->id);
        CpInputContext::assertVisibleSelections($link, $owner ? CpInputContext::storedSelections($layoutField instanceof HyperField ? $layoutField : $field, $owner) : null);
        $form = LinkLayout::createForm($field, $link, false, [
            'namespace' => $this->request->getRequiredBodyParam('namespace'),
            'registerDeltas' => false,
            'visibleElements' => $this->request->getBodyParam('visibleElements', []),
            'staticElements' => $this->request->getBodyParam('staticElements', []),
        ]);
        $tabs = [];

        foreach ($form->tabs as $tab) {
            $elements = [];

            foreach ($tab->elements as [$element, $conditional, $html, $static]) {
                if ($conditional) {
                    $elements[] = ['uid' => $element->uid, 'html' => $html, 'static' => $static];
                }
            }

            $tabs[] = ['uid' => $tab->getUid(), 'label' => $tab->getName(), 'elements' => $elements];
        }

        return $this->asJson([
            'tabs' => $tabs,
            'headHtml' => $this->getView()->getHeadHtml(),
            'bodyHtml' => str_replace(
                ['new Craft.MatrixInput(', 'Neo.createInput(', 'new Craft.ContentBlockEditor('],
                ['new Craft.Hyper.MatrixInput(', 'Craft.Hyper.NeoInput(', 'new Craft.Hyper.ContentBlockEditor('],
                $this->getView()->getBodyHtml(),
            ),
        ]);
    }

    public function actionPreviewEmbed(): Response
    {
        $this->requireCpRequest();

        $this->_requireOwnerElementAccess();

        $url = (string)$this->request->getParam('value');
        $fieldId = $this->request->getParam('fieldId');
        $linkTypeHandle = (string)$this->request->getParam('linkTypeHandle', '');

        // Allowlist / scheme gate before any network I/O (Astra H3-A03).
        $embedLink = $this->_resolveEmbedLinkType($fieldId, $linkTypeHandle);

        // A rendered field token does not authorize a generic metadata fetch.
        // Resolve an enabled type before applying that type's configured policy.
        if (!$embedLink) {
            throw new NotFoundHttpException('Embed link type not found.');
        }

        if (!$embedLink->isEmbedUrlAllowed($url)) {
            return $this->asFailure(Craft::t('hyper', 'URL domain not allowed.'));
        }

        $data = Embed::fetchEmbedData($url, $embedLink->getEffectiveAllowedDomains());

        if (isset($data['error'])) {
            return $this->asFailure($data['error']);
        }

        // Reject metadata whose final URL left the allowlist (open redirects).
        $finalUrl = is_string($data['url'] ?? null) ? (string)$data['url'] : $url;

        if (!$embedLink->isEmbedUrlAllowed($finalUrl)) {
            return $this->asFailure(Craft::t('hyper', 'URL domain not allowed.'));
        }

        $html = $data['code'] ?? '';
        $preview = Embed::getPreviewHtml($html);

        return $this->asSuccess(null, ['data' => $data, 'preview' => $preview]);
    }


    // Private Methods
    // =========================================================================

    private function _resolveEmbedLinkType(mixed $fieldId, string $linkTypeHandle): ?Embed
    {
        if (!$fieldId || $linkTypeHandle === '') {
            return null;
        }

        $field = Craft::$app->getFields()->getFieldById((int)$fieldId);

        if (!$field instanceof HyperField) {
            return null;
        }

        foreach ($field->getLinkTypes() as $linkType) {
            if ($linkType->handle === $linkTypeHandle && $linkType instanceof Embed && $linkType->enabled) {
                return $linkType;
            }
        }

        return null;
    }

    /** Validate the rendered field context before resolving any author-supplied content. */
    private function _matrixEntryFromRequest(): array
    {
        $this->requireCpRequest();
        $this->requirePostRequest();

        $hyperFieldId = (int)$this->request->getRequiredBodyParam('hyperFieldId');
        $this->_requireOwnerElementAccess($hyperFieldId);

        // Override `MatrixController::actionCreateEntry` to handle non-saved-element owners.
        $fieldId = $this->request->getRequiredBodyParam('fieldId');
        $entryTypeId = $this->request->getRequiredBodyParam('entryTypeId');
        $siteId = $this->request->getRequiredBodyParam('siteId');

        $field = Craft::$app->getFields()->getFieldById($fieldId);
        $hyperField = Craft::$app->getFields()->getFieldById($hyperFieldId);
        $allowed = false;

        if ($hyperField instanceof HyperField) {
            foreach ($hyperField->getLinkTypes() as $linkType) {
                // Include disabled types, whose saved links still render their Matrix fields.
                if (!$linkType instanceof MissingLink && $linkType->getFieldLayout()?->getFieldById($fieldId) instanceof \craft\fields\Matrix) {
                    $allowed = true;
                }
            }
        }

        if (!$allowed || !$field instanceof \craft\fields\Matrix) {
            throw new ForbiddenHttpException('Matrix field is not part of this Hyper input.');
        }

        $entryType = Craft::$app->getEntries()->getEntryTypeById($entryTypeId);

        if (!$entryType || !in_array((int)$entryTypeId, array_map(static fn($type) => (int)$type->id, $field->getEntryTypes()), true)) {
            throw new ForbiddenHttpException('Entry type is not allowed by this Matrix field.');
        }

        $entry = Craft::createObject([
            'class' => Entry::class,
            'siteId' => $siteId,
            'uid' => StringHelper::UUID(),
            'typeId' => $entryType->id,
            'fieldId' => $fieldId,
            'slug' => ElementHelper::tempSlug(),
        ]);

        $entry->setScenario(Element::SCENARIO_ESSENTIALS);

        // JSON-owned blocks have no database ID to duplicate. Hydrate only their
        // field values into a fresh entry; identity/type/ownership stay server-owned.
        $entryData = $this->request->getBodyParam('entryData');

        if (is_array($entryData) && is_array($entryData['fields'] ?? null)) {
            $handles = array_map(static fn($customField) => $customField->handle, $entry->getFieldLayout()->getCustomFields());
            $entry->setFieldValues(array_intersect_key($entryData['fields'], array_flip($handles)));
            CpInputContext::assertVisibleSelections($entry);
        }

        return [$entry, $field];
    }

    /** Render the conditional layout elements of a nested element that only exists in a link's JSON. */
    private function _fieldLayoutResponse(ElementInterface $element): Response
    {
        $view = $this->getView();
        $namespace = $this->request->getRequiredBodyParam('namespace');
        $form = $element->getFieldLayout()->createForm($element, false, [
            'namespace' => $namespace,
            'registerDeltas' => false,
            'visibleElements' => $this->request->getBodyParam('visibleLayoutElements', []),
            'staticElements' => $this->request->getBodyParam('staticLayoutElements', []),
        ]);
        $missingElements = [];

        foreach ($form->tabs as $tab) {
            if (!$tab->getUid()) {
                continue;
            }

            $elements = [];

            foreach ($tab->elements as [$layoutElement, $conditional, $html, $static]) {
                if ($conditional) {
                    $elements[] = ['uid' => $layoutElement->uid, 'html' => $html, 'static' => $static];
                }
            }

            $missingElements[] = ['uid' => $tab->getUid(), 'id' => $tab->getId(), 'elements' => $elements];
        }

        $tabs = $form->getTabMenu();
        $tabHtml = count($tabs) > 1 ? $view->namespaceInputs(fn() => $view->renderTemplate('_includes/tabs.twig', [
            'tabs' => $tabs,
            'selectedTab' => $this->request->getBodyParam('selectedTab'),
        ]), $namespace) : null;

        return $this->asJson([
            'tabs' => $tabHtml,
            'missingElements' => $missingElements,
            'headHtml' => $view->getHeadHtml(),
            'bodyHtml' => $view->getBodyHtml(),
            'uiLabel' => $element->getUiLabel(),
        ]);
    }

    /**
     * Checks the editor can edit the owner in the request's input context, and returns that owner.
     */
    private function _requireOwnerElementAccess(?int $contextFieldId = null): ?ElementInterface
    {
        // Craft prefers query parameters, while POST actions consume body parameters.
        // Never authorize one context and then hydrate content using a different one.
        foreach (['fieldId', 'hyperFieldId', 'siteId', 'elementId', 'inputContext'] as $name) {
            $queryValue = $this->request->getQueryParam($name);
            $bodyValue = $this->request->getBodyParam($name);

            if (($queryValue !== null && !is_scalar($queryValue))
                || ($bodyValue !== null && !is_scalar($bodyValue))
                || ($queryValue !== null && $bodyValue !== null && (string)$queryValue !== (string)$bodyValue)) {
                throw new ForbiddenHttpException('Invalid or conflicting Hyper input context.');
            }
        }

        $user = Craft::$app->getUser()->getIdentity();
        $siteId = (int)($this->request->getParam('siteId') ?: Craft::$app->getSites()->getCurrentSite()->id);
        $elementId = (int)$this->request->getParam('elementId') ?: null;
        $fieldId = $contextFieldId ?? (int)$this->request->getParam('fieldId');
        $token = (string)$this->request->getParam('inputContext', '');
        $site = Craft::$app->getSites()->getSiteById($siteId);

        if (!$user || !$site) {
            throw new ForbiddenHttpException('User is not authorized to edit this site.');
        }

        $context = [];

        if (!$user->admin || $token !== '') {
            $context = CpInputContext::validate($token, $fieldId, $siteId, $elementId);
            // Omitting the request owner must never remove the signed owner's permission check.
            $elementId = $context['ownerId'];
        }

        $element = $elementId ? Craft::$app->getElements()->getElementById($elementId, null, $siteId) : null;

        // Like Craft, only require site access for localized owners. Users and addresses always render
        // for the primary site, which editors limited to other sites can't edit. Inputs without a saved
        // owner use the type signed for them, and contexts signed before that keep the check.
        $localized = $element ? $element::isLocalized() : ($context['ownerLocalized'] ?? true);

        if (!$user->admin && Craft::$app->getIsMultiSite() && $localized && !$user->can("editSite:$site->uid")) {
            throw new ForbiddenHttpException('User is not authorized to edit this site.');
        }

        if (!$elementId) {
            return null;
        }

        if (!$element || !Craft::$app->getElements()->canSave($element)) {
            throw new ForbiddenHttpException('User is not authorized to edit this element.');
        }

        return $element;
    }
}
