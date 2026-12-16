<?php
namespace verbb\hyper\services;

use verbb\hyper\base\ElementLink;
use verbb\hyper\base\Link;
use verbb\hyper\base\LinkInterface;
use verbb\hyper\fields\HyperField;
use verbb\hyper\models\LinkCollection;
use verbb\hyper\models\LinkCollectionInterface;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\elements\db\ElementQueryInterface;
use craft\elements\Entry;

class MultisiteLinks extends Component
{
    // Properties
    // =========================================================================

    private array $_propagating = [];


    // Public Methods
    // =========================================================================

    public function resolveElement(
        string $elementType,
        int $referenceId,
        ?int $siteId,
        mixed $status,
        ?callable $modifyQuery = null,
    ): ?ElementInterface {
        if (!$referenceId) {
            return null;
        }

        $query = $elementType::find()
            ->id($referenceId)
            ->status($status);

        if ($siteId) {
            $query->siteId($siteId);
        }

        if ($modifyQuery) {
            $modifyQuery($query, $status);
        }

        if ($element = $query->one()) {
            return $element;
        }

        if (!$siteId) {
            return null;
        }

        $reference = $elementType::find()
            ->id($referenceId)
            ->site('*')
            ->status(null)
            ->one();

        if (!$reference) {
            return null;
        }

        $localizedQuery = $elementType::find()
            ->siteId($siteId)
            ->status($status)
            ->where(['elements.canonicalId' => $reference->getCanonicalId()]);

        if ($modifyQuery) {
            $modifyQuery($localizedQuery, $status);
        }

        return $localizedQuery->one();
    }

    public function shouldLocalizePropagatedValue(HyperField $field, ElementInterface $element): bool
    {
        // Craft copies every value to a site that is new to the element without calling propagateValue(),
        // which localizes shared values on later saves. Localize that copy too, whatever the translation method.
        if (
            $element->propagating &&
            isset($element->propagatingFrom) &&
            (
                ($element->isNewForSite && !isset($element->duplicateOf)) ||
                ($element->propagateAll && $field->getTranslationKey($element) !== $field->getTranslationKey($element->propagatingFrom))
            )
        ) {
            return true;
        }

        if (
            !$element->propagating &&
            isset($element->duplicateOf) &&
            ($element->propagateAll || $element->isNewForSite) &&
            $field->getTranslationKey($element) !== $field->getTranslationKey($element->duplicateOf)
        ) {
            return true;
        }

        return false;
    }

    public function localizeEmbeddedValue(HyperField $field, LinkCollection $collection, ElementInterface $element): LinkCollection
    {
        if (!class_exists(\verbb\vizy\elements\Block::class) || !$element instanceof \verbb\vizy\elements\Block) {
            return $collection;
        }

        // Find the element that owns the outermost Vizy block, and the field that block holds.
        $block = $element;
        $inner = $field;

        while (($owner = $block->getOwner()) instanceof \verbb\vizy\elements\Block) {
            $inner = $this->_vizyFieldForBlock($owner, $block);

            if (!$inner) {
                return $collection;
            }

            $block = $owner;
        }

        // Only propagation from another site copies the document. Duplicates, such as drafts, keep each site's own content.
        if (
            !$owner instanceof ElementInterface ||
            !$owner->propagating ||
            !isset($owner->propagatingFrom) ||
            isset($owner->duplicateOf) ||
            $owner->propagatingFrom->siteId === $owner->siteId
        ) {
            return $collection;
        }

        $from = $owner->propagatingFrom;
        $vizyField = $this->_vizyFieldForBlock($owner, $block);

        if (!$vizyField) {
            return $collection;
        }

        // Craft copies the whole Vizy document to a new site, and the edited document to sites that share
        // it. No Hyper hook runs for that copy, so localize when it is serialized for the destination site.
        $copied = $owner->isNewForSite || $owner->propagateAll || (
            $from->isFieldDirty($vizyField->handle) &&
            $vizyField->getTranslationKey($owner) === $vizyField->getTranslationKey($from)
        );

        // A shared Vizy field restores each site's own content for its translatable fields.
        $restored = !$owner->isNewForSite &&
            $vizyField->translationMethod === Field::TRANSLATION_METHOD_NONE &&
            $inner->translationMethod !== Field::TRANSLATION_METHOD_NONE;

        if (!$copied || $restored) {
            return $collection;
        }

        return $this->localizeLinkCollection($field, $collection, $element, $from->siteId);
    }

    public function localizeLinkCollection(
        HyperField $field,
        LinkCollectionInterface $collection,
        ElementInterface $element,
        ?int $sourceSiteId = null,
    ): LinkCollection {
        $sourceSiteId ??= $element->propagatingFrom->siteId ?? $element->duplicateOf->siteId ?? $element->siteId;
        $targetSiteId = $element->siteId;

        if ($sourceSiteId === $targetSiteId) {
            return $collection;
        }

        $links = [];
        $payloads = [];

        foreach ($collection->getLinks() as $link) {
            if (!$link instanceof LinkInterface) {
                continue;
            }

            $links[] = $link;
            $payloads[] = $link->getSerializedValues();
        }

        $payloads = $this->_localizeElementLinkPayloads($links, $payloads, $targetSiteId);

        return new LinkCollection($field, $payloads, $element);
    }

    public function propagateLinkStructure(HyperField $field, ElementInterface $element, LinkCollectionInterface $collection): void
    {
        // Opt-in, because Craft otherwise keeps each site's translated value independent
        // after the owner first propagates.
        if (!$field->multipleLinks || !$field->syncLinksAcrossSites || $element->propagating) {
            return;
        }

        if ($field->translationMethod !== Field::TRANSLATION_METHOD_SITE) {
            return;
        }

        if (!$element->id || !$element->siteId || !$element::isLocalized()) {
            return;
        }

        if (!$element instanceof Entry) {
            return;
        }

        if (!$element->isFieldDirty($field->handle)) {
            return;
        }

        // Saving a translated owner must not start another pass through its siblings.
        $key = $element->id . ':' . $field->id;

        if (isset($this->_propagating[$key])) {
            return;
        }

        $this->_propagating[$key] = true;

        try {
            foreach ($element->getLocalized()->all() as $localizedElement) {
                if (!$localizedElement instanceof Entry || $localizedElement->siteId === $element->siteId) {
                    continue;
                }

                $existing = $localizedElement->getFieldValue($field->handle);

                if (!$existing instanceof LinkCollection) {
                    $existing = new LinkCollection($field, [], $localizedElement);
                }

                // Empty label-only rows still have identity and saved translation choices.
                if ($existing->getLinks() === []) {
                    $merged = $this->localizeLinkCollection(
                        $field,
                        $collection,
                        $localizedElement,
                        $element->siteId,
                    );
                } else {
                    $merged = $this->mergeStructuralLinks(
                        $field,
                        $collection,
                        $existing,
                        $element->siteId,
                        $localizedElement->siteId,
                        $localizedElement,
                    );
                }

                if ($this->_serializeLinks($merged) === $this->_serializeLinks($existing)) {
                    continue;
                }

                $localizedElement->setFieldValue($field->handle, $merged);
                $wasPropagating = $localizedElement->propagating;

                // Source selections were authorized before saving. This internal sibling
                // save is propagation, even when the editor cannot access the target site.
                $localizedElement->propagating = true;

                try {
                    if (!Craft::$app->getElements()->saveElement($localizedElement, false, false, false)) {
                        throw new \RuntimeException('Unable to propagate Hyper link structure.');
                    }
                } finally {
                    $localizedElement->propagating = $wasPropagating;
                }
            }
        } finally {
            unset($this->_propagating[$key]);
        }
    }

    public function mergeStructuralLinks(
        HyperField $field,
        LinkCollectionInterface $source,
        LinkCollectionInterface $target,
        int $sourceSiteId,
        int $targetSiteId,
        ?ElementInterface $targetElement = null,
    ): LinkCollection {
        $sourceLinks = $source->getLinks();
        $targetLinks = $target->getLinks();
        $payloads = [];

        // Index target translations by content uid when available (Astra H3-A05).
        $targetByUid = [];

        foreach ($targetLinks as $targetLink) {
            if (!$targetLink instanceof LinkInterface) {
                continue;
            }

            $uid = $targetLink->uid ?? null;

            if (is_string($uid) && $uid !== '') {
                $targetByUid[$uid] = $targetLink;
            }
        }

        $targetUids = array_map(static fn($link) => $link instanceof Link && $link->hasLegacyIdentity() ? null : ($link->uid ?? null), $targetLinks);
        $links = [];

        foreach ($sourceLinks as $index => $sourceLink) {
            if (!$sourceLink instanceof LinkInterface) {
                continue;
            }

            $sourceUid = $sourceLink->uid;
            $sourceLegacy = $sourceLink instanceof Link ? $sourceLink->hasLegacyIdentity() : !$sourceUid;
            $targetLink = $sourceUid ? ($targetByUid[$sourceUid] ?? null) : null;
            $positionalTarget = $targetLinks[$index] ?? null;

            // Adopt legacy identity only where one side originally lacked a UID. A new
            // fully identified occurrence must never steal another row's translation.
            if (!$targetLink && $positionalTarget && ($sourceLegacy || empty($targetUids[$index]))) {
                $targetLink = $positionalTarget;
                $sourceLink->uid = $sourceUid ?: ($targetUids[$index] ?? null);
            }

            $payload = $sourceLink->getSerializedValues();

            if ($targetLink instanceof LinkInterface) {
                // A cleared label is a saved translation choice for an existing occurrence.
                $payload['linkText'] = $targetLink->getCustomLinkText();

                $targetPayload = $targetLink->getSerializedValues();

                // An empty field bag also belongs to this saved translation.
                $payload['fields'] = $targetPayload['fields'] ?? [];
            }

            $links[] = $sourceLink;
            $payloads[] = $payload;
        }

        $payloads = $this->_localizeElementLinkPayloads($links, $payloads, $targetSiteId);

        return $field->normalizeValue($payloads, $targetElement);
    }

    public function localizeElementLinkPayload(array $payload, ElementLink $link, int $targetSiteId): array
    {
        return $this->_localizeElementLinkPayloads([$link], [$payload], $targetSiteId)[0];
    }


    // Private Methods
    // =========================================================================

    /**
     * Points each element link at its translation on the target site, when one is enabled there. Destinations
     * are looked up together for each link type that uses Hyper's own query, so a long list doesn't cost a query per
     * link for each other site.
     */
    private function _localizeElementLinkPayloads(array $links, array $payloads, int $targetSiteId): array
    {
        // Group the destinations by link type, which decides the element type and the query conditions.
        $groups = [];

        foreach ($links as $key => $link) {
            if (!$link instanceof ElementLink || !$link::elementType()::isLocalized()) {
                continue;
            }

            $linkValue = $payloads[$key]['linkValue'] ?? null;
            $referenceId = (int)(is_array($linkValue) ? ($linkValue[0] ?? 0) : $linkValue) ?: null;

            if (!$referenceId) {
                continue;
            }

            // A type with its own query conditions may read them from the link, so it's looked up alone.
            $groupKey = $link::usesHyperElementQuery() ? get_class($link) . ':' . $link->handle : 'link:' . $key;
            $groups[$groupKey]['link'] ??= $link;
            $groups[$groupKey]['keys'][$key] = $referenceId;
        }

        foreach ($groups as $group) {
            $elements = $this->_resolveLocalizedElements($group['link'], array_values(array_unique($group['keys'])), $targetSiteId);

            foreach ($group['keys'] as $key => $referenceId) {
                if ($element = $elements[$referenceId] ?? null) {
                    $payloads[$key]['linkValue'] = [$element->id];
                    $payloads[$key]['linkSiteId'] = $targetSiteId;
                }
            }
        }

        return $payloads;
    }

    /**
     * Batched form of resolveElement() for localization, keyed by reference ID. The link's query conditions
     * apply once to the whole batch, so every link in it must share them.
     */
    private function _resolveLocalizedElements(ElementLink $link, array $referenceIds, int $targetSiteId): array
    {
        $elementType = $link::elementType();

        // Publication dates and the overall Enabled setting are shared by every site, so only a copy
        // switched off for the destination site keeps the source reference, as for a single link.
        $modifyQuery = static function(ElementQueryInterface $query) use ($link): void {
            $link->modifyElementQuery($query, null);
            $query->andWhere(['elements_sites.enabled' => true]);
        };

        $query = $elementType::find()
            ->id($referenceIds)
            ->siteId($targetSiteId)
            ->status(null);

        $modifyQuery($query);
        $elements = [];

        foreach ($query->all() as $element) {
            $elements[$element->id] = $element;
        }

        $missingIds = array_values(array_diff($referenceIds, array_keys($elements)));

        if (!$missingIds) {
            return $elements;
        }

        // Fall back to another element with the same canonical element on the destination site, as resolveElement() does.
        $canonicalIds = [];

        foreach ($elementType::find()->id($missingIds)->site('*')->status(null)->all() as $reference) {
            $canonicalIds[$reference->id] ??= $reference->getCanonicalId();
        }

        if (!$canonicalIds) {
            return $elements;
        }

        $localizedQuery = $elementType::find()
            ->siteId($targetSiteId)
            ->status(null)
            ->where(['elements.canonicalId' => array_values(array_unique($canonicalIds))]);

        $modifyQuery($localizedQuery);
        $localized = [];

        foreach ($localizedQuery->all() as $element) {
            $localized[$element->getCanonicalId()] ??= $element;
        }

        foreach ($canonicalIds as $referenceId => $canonicalId) {
            if (isset($localized[$canonicalId])) {
                $elements[$referenceId] = $localized[$canonicalId];
            }
        }

        return $elements;
    }

    private function _serializeLinks(LinkCollectionInterface $collection): string
    {
        return json_encode($collection->serializeValues());
    }

    private function _vizyFieldForBlock(ElementInterface $owner, \verbb\vizy\elements\Block $block): ?\verbb\vizy\fields\VizyField
    {
        $layoutUid = $block->getFieldLayout()?->uid;

        if (!$layoutUid) {
            return null;
        }

        foreach ($owner->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$field instanceof \verbb\vizy\fields\VizyField) {
                continue;
            }

            foreach ($field->getBlockTypes() as $blockType) {
                if ($blockType->getFieldLayout()?->uid === $layoutUid) {
                    return $field;
                }
            }
        }

        return null;
    }
}
