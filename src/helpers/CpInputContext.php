<?php
namespace verbb\hyper\helpers;

use verbb\hyper\base\ElementLink;
use verbb\hyper\base\Link;
use verbb\hyper\base\LinkInterface;
use verbb\hyper\fields\HyperField;
use verbb\hyper\models\LinkCollectionInterface;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\db\ElementQueryInterface;
use craft\fields\BaseRelationField;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\helpers\Json;

use yii\queue\ExecEvent;
use yii\queue\Queue;
use yii\web\ForbiddenHttpException;

class CpInputContext
{
    // Static Properties
    // =========================================================================

    private static array $_queueJobs = [];


    // Static Methods
    // =========================================================================

    /**
     * Whether saves made now belong to the CP user's own request, so editor checks apply. Craft's web
     * runner executes queue jobs inside whichever CP request triggered it, as that user or a guest.
     * A job's saves aren't that user's input, so they skip the checks, as they do on the console.
     *
     * @internal
     */
    public static function isEditorRequest(): bool
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest() || !$request->getIsCpRequest()) {
            return false;
        }

        foreach (self::$_queueJobs as $event) {
            // A job another handler skips before it runs gets no after-event to remove it.
            if (!$event->handled) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a queue job is running in this process, whether from the console or Craft's web runner.
     *
     * @internal
     */
    public static function isRunningQueueJob(): bool
    {
        foreach (self::$_queueJobs as $event) {
            if (!$event->handled) {
                return true;
            }
        }

        return false;
    }

    /**
     * @internal Registered for queue execution events.
     */
    public static function trackQueueJob(ExecEvent $event): void
    {
        if ($event->name === Queue::EVENT_BEFORE_EXEC) {
            self::$_queueJobs[] = $event;
        } else {
            self::$_queueJobs = array_values(array_filter(self::$_queueJobs, static fn(ExecEvent $job): bool => $job !== $event && !$job->handled));
        }
    }

    /**
     * @internal Registered for the end of a queue run.
     */
    public static function resetQueueJobs(): void
    {
        self::$_queueJobs = [];
    }

    public static function create(HyperField $field, ?ElementInterface $owner): ?string
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest() || !$request->getIsCpRequest() || !Craft::$app->getUser()->getId()) {
            return null;
        }

        // A link isn't an owner in its own right, so a nested input takes its site rules from the
        // nearest real owner. Craft only checks site access for localized element types.
        $siteOwner = $owner;

        while ($siteOwner instanceof Link) {
            $siteOwner = $siteOwner->getOwner();
        }

        // Unsaved/nested inputs need proof that this field was rendered in an authorized
        // editor. A caller cannot obtain that proof by omitting or swapping an owner ID.
        return Craft::$app->getSecurity()->hashData(Json::encode([
            'userId' => Craft::$app->getUser()->getId(),
            'fieldId' => (int)$field->id,
            'siteId' => (int)($owner?->siteId ?? Craft::$app->getSites()->getCurrentSite()->id),
            'ownerId' => $owner instanceof LinkInterface ? null : $owner?->id,
            'ownerLocalized' => !$siteOwner || $siteOwner::isLocalized(),
            'expires' => time() + 86400,
        ]));
    }

    /**
     * Rejects selections the current user can't view. `$isStored` lets a save keep selections the
     * owner already stores, as Craft's relation fields keep existing selections, so only added or changed ones are checked.
     */
    public static function assertVisibleSelections(ElementInterface $element, ?callable $isStored = null): void
    {
        if (!self::isEditorRequest()) {
            return;
        }

        self::_walkSelections($element, static function(ElementInterface|string $selected) use ($isStored): void {
            self::_assertSelection($selected, $isStored);
        });
    }

    /**
     * Returns a matcher for selections the owner's field already stores. Stored content is only
     * read when a selection fails the view check, so ordinary saves skip the extra queries.
     */
    public static function storedSelections(HyperField $field, ElementInterface $owner): callable
    {
        $keys = null;

        return static function(ElementInterface|string $selected) use (&$keys, $field, $owner): bool {
            $keys ??= self::_storedSelectionKeys($field, $owner);
            $key = self::_selectionKey($selected);

            return $key !== null && isset($keys[$key]);
        };
    }

    /**
     * Rejects selections the current user can't view in Hyper fields inside the element's Vizy blocks.
     * Vizy blocks aren't saved as elements, so those fields never get their own save check and are
     * checked when their owner saves. Selections the owner already stores in the same field are kept.
     */
    public static function assertVisibleVizySelections(ElementInterface $owner): void
    {
        // Vizy saves a synthetic block element for each of its blocks, which its owner's walk covers.
        if (!class_exists(\verbb\vizy\fields\VizyField::class) || $owner instanceof \verbb\vizy\elements\Block || $owner->propagating || $owner->getIsRevision() || !self::isEditorRequest()) {
            return;
        }

        $keys = null;

        self::_walkVizyLinks($owner, static function(FieldInterface $field, ElementInterface|string $link) use (&$keys, $owner): void {
            $isStored = static function(ElementInterface|string $selected) use (&$keys, $field, $owner): bool {
                $keys ??= self::_storedVizySelectionKeys($owner);
                $key = self::_selectionKey($selected);

                return $key !== null && isset($keys[$field->id . ':' . $key]);
            };

            if (is_string($link)) {
                self::_assertSelection($link, $isStored);
            } else {
                self::assertVisibleSelections($link, $isStored);
            }
        });
    }

    public static function validate(string $token, int $fieldId, int $siteId, ?int $ownerId): array
    {
        $raw = Craft::$app->getSecurity()->validateData($token);
        $data = $raw === false ? null : Json::decodeIfJson($raw);

        if (!is_array($data)
            || ($data['userId'] ?? null) !== Craft::$app->getUser()->getId()
            || ($data['fieldId'] ?? null) !== $fieldId
            || ($data['siteId'] ?? null) !== $siteId
            || ($data['expires'] ?? 0) < time()
            || ($ownerId && $ownerId !== ($data['ownerId'] ?? null))) {
            throw new ForbiddenHttpException('Invalid or expired Hyper input context. Reload the editor.');
        }

        return $data;
    }

    private static function _assertSelection(ElementInterface|string $selected, ?callable $isStored): void
    {
        $allowed = is_string($selected) ? Craft::$app->getUser()->getIsAdmin() : Craft::$app->getElements()->canView($selected);

        if ($allowed || ($isStored && $isStored($selected))) {
            return;
        }

        throw new ForbiddenHttpException(is_string($selected)
            ? 'This Vizy content can’t be saved, because Hyper can’t check the links in it. Hyper may need to be updated to support this version of Vizy.'
            : 'User is not authorized to view a selected element.');
    }

    /**
     * Calls `$visit` with each selected element. Vizy content Hyper can't read could hold any selection, so
     * `$visit` gets a key for the whole value instead, which is only the same when the content is unchanged.
     */
    private static function _walkSelections(ElementInterface $element, callable $visit): void
    {
        if ($element instanceof ElementLink) {
            foreach ($element->getElements() ?: array_filter([self::_otherSiteSelection($element)]) as $selected) {
                $visit($selected);
            }
        }

        // Posted clipboard content can contain relation fields as well as the main link.
        // Rendering a native chip does not itself enforce canView on its supplied element.
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $nestedQuery = $field instanceof Matrix || (class_exists(\benf\neo\Field::class) && $field instanceof \benf\neo\Field);

            if ($field instanceof BaseRelationField || $nestedQuery) {
                $related = $element->getFieldValue($field->handle);

                if ($field instanceof BaseRelationField && $related instanceof ElementQueryInterface) {
                    $related = (clone $related)
                        ->drafts(null)
                        ->status(null)
                        ->limit(null)
                        ->unique()
                        ->eagerly(false);
                }

                foreach ($related->all() as $selected) {
                    if (!$nestedQuery || $selected->id) {
                        $visit($selected);
                    }

                    if ($nestedQuery) {
                        self::_walkSelections($selected, $visit);
                    }
                }
            } elseif ($field instanceof ContentBlock) {
                $block = $element->getFieldValue($field->handle);

                if ($block instanceof ElementInterface) {
                    if ($block->id) {
                        $visit($block);
                    }

                    self::_walkSelections($block, $visit);
                }
            } elseif ($field instanceof HyperField) {
                $links = $element->getFieldValue($field->handle);

                if ($links instanceof LinkCollectionInterface) {
                    foreach ($links->getLinks() as $link) {
                        self::_walkSelections($link, $visit);
                    }
                }
            } elseif (VizyBlocks::isVizyField($field)) {
                $value = $element->getFieldValue($field->handle);

                if ($value instanceof \verbb\vizy\models\NodeCollection) {
                    self::_walkVizySelections($value->getNodes(), $element, $visit);
                } elseif ($value instanceof \verbb\vizy\document\VizyDocument) {
                    foreach (VizyBlocks::getBlockElements($value) as $block) {
                        self::_walkSelections($block, $visit);
                    }
                } elseif (!VizyBlocks::isReadable($value)) {
                    $visit(self::_unreadableKey($field, $value, $element));
                }
            }
        }
    }

    private static function _walkVizySelections(array $nodes, ElementInterface $owner, callable $visit): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof \verbb\vizy\nodes\VizyBlock) {
                $block = $node->getBlockElement($owner);

                foreach ($block->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    $block->setFieldValue($field->handle, $node->getFieldValue($field->handle));
                }

                self::_walkSelections($block, $visit);
            }

            self::_walkVizySelections($node->getContent(), $owner, $visit);
        }
    }

    /**
     * Calls `$visit` with each link in Hyper fields inside the element's Vizy blocks, including Vizy
     * fields nested in those blocks. Native relation fields in the blocks are left alone, as they are
     * at the top level.
     */
    private static function _walkVizyLinks(ElementInterface $element, callable $visit): void
    {
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof \verbb\vizy\fields\VizyField) {
                $value = $element->getFieldValue($field->handle);

                if ($value instanceof \verbb\vizy\models\NodeCollection) {
                    self::_walkVizyNodeLinks($value->getNodes(), $visit);
                } elseif ($value instanceof \verbb\vizy\document\VizyDocument) {
                    foreach (VizyBlocks::getBlockElements($value) as $block) {
                        self::_walkVizyBlockLinks($block, $visit);
                    }
                } elseif (!VizyBlocks::isReadable($value)) {
                    $visit($field, self::_unreadableKey($field, $value, $element));
                }
            }
        }
    }

    private static function _walkVizyBlockLinks(ElementInterface $block, callable $visit): void
    {
        foreach ($block->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$field instanceof HyperField) {
                continue;
            }

            $links = $block->getFieldValue($field->handle);

            if ($links instanceof LinkCollectionInterface) {
                foreach ($links->getLinks() as $link) {
                    $visit($field, $link);
                }
            }
        }

        // Vizy fields inside the Block
        self::_walkVizyLinks($block, $visit);
    }

    private static function _walkVizyNodeLinks(array $nodes, callable $visit): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof \verbb\vizy\nodes\VizyBlock) {
                foreach ($node->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    if ($field instanceof HyperField) {
                        $links = $node->getFieldValue($field->handle);

                        if ($links instanceof LinkCollectionInterface) {
                            foreach ($links->getLinks() as $link) {
                                $visit($field, $link);
                            }
                        }
                    } elseif ($field instanceof \verbb\vizy\fields\VizyField) {
                        $nested = $node->getFieldValue($field->handle);

                        if ($nested instanceof \verbb\vizy\models\NodeCollection) {
                            self::_walkVizyNodeLinks($nested->getNodes(), $visit);
                        }
                    }
                }
            }

            self::_walkVizyNodeLinks($node->getContent(), $visit);
        }
    }

    /**
     * Finds the copy on another site of a target that is missing on the link's own site. Propagation
     * resolves the same ID on sibling sites, so a target that exists elsewhere is still a selection.
     * Sites are preferred in a fixed order (the link's site, then the primary site) so stored and
     * posted content resolve the same copy.
     */
    private static function _otherSiteSelection(ElementLink $link): ?ElementInterface
    {
        $elementType = $link::elementType();
        $linkValue = $link->linkValue;
        $targetId = (int)(is_array($linkValue) ? ($linkValue[0] ?? 0) : $linkValue);

        if (!$targetId || !$elementType::isLocalized()) {
            return null;
        }

        $sites = Craft::$app->getSites();
        $siteId = $link->linkSiteId ?? $link->ownerSiteId ?? $sites->getCurrentSite()->id;

        return $elementType::find()
            ->id($targetId)
            ->site('*')
            ->unique()
            ->preferSites([$siteId, $sites->getPrimarySite()->id])
            ->status(null)
            ->one();
    }

    /**
     * Only content already in the database counts, re-read by ID so posted values can't add to it:
     * the owner itself, the canonical element of a draft, and the element Craft is duplicating
     * (which is also the draft when one is applied).
     */
    private static function _storedElements(ElementInterface $owner): array
    {
        if ($owner instanceof LinkInterface) {
            return [];
        }

        $sources = [];

        if ($owner->id) {
            $sources[] = [$owner::class, $owner->id, $owner->siteId];
        }

        if ($owner->getIsDerivative()) {
            $sources[] = [$owner::class, $owner->getCanonicalId(), $owner->siteId];
        }

        if ($owner->duplicateOf?->id) {
            $sources[] = [$owner->duplicateOf::class, $owner->duplicateOf->id, $owner->duplicateOf->siteId];
        }

        $elements = [];

        foreach ($sources as [$class, $id, $siteId]) {
            $stored = Craft::$app->getElements()->getElementById($id, $class, $siteId);

            if ($stored) {
                $elements[] = $stored;
            }
        }

        return $elements;
    }

    private static function _storedSelectionKeys(HyperField $field, ElementInterface $owner): array
    {
        // Keys include the site, so re-siting a stored target is still a new selection.
        $keys = [];

        foreach (self::_storedElements($owner) as $stored) {
            // Match by ID, since a changed entry type can reuse the handle for a different field.
            if ($stored->getFieldLayout()?->getFieldByHandle($field->handle)?->id !== $field->id) {
                continue;
            }

            $links = $stored->getFieldValue($field->handle);

            if (!$links instanceof LinkCollectionInterface) {
                continue;
            }

            foreach ($links->getLinks() as $link) {
                self::_walkSelections($link, static function(ElementInterface|string $selected) use (&$keys): void {
                    $key = self::_selectionKey($selected);

                    if ($key !== null) {
                        $keys[$key] = true;
                    }
                });
            }
        }

        return $keys;
    }

    private static function _storedVizySelectionKeys(ElementInterface $owner): array
    {
        // Hyper fields inside Vizy blocks aren't in the stored element's own layout, so its Vizy content
        // is walked instead. Keys include the Hyper field's ID, as the top-level baseline matches by field.
        $keys = [];

        foreach (self::_storedElements($owner) as $stored) {
            self::_walkVizyLinks($stored, static function(FieldInterface $field, ElementInterface|string $link) use (&$keys): void {
                if (is_string($link)) {
                    $keys[$field->id . ':' . $link] = true;

                    return;
                }

                self::_walkSelections($link, static function(ElementInterface|string $selected) use (&$keys, $field): void {
                    $key = self::_selectionKey($selected);

                    if ($key !== null) {
                        $keys[$field->id . ':' . $key] = true;
                    }
                });
            });
        }

        return $keys;
    }

    private static function _unreadableKey(FieldInterface $field, mixed $value, ElementInterface $element): string
    {
        return 'vizy:' . $field->uid . ':' . sha1(Json::encode($field->serializeValue($value, $element)));
    }

    private static function _selectionKey(ElementInterface|string $element): ?string
    {
        if (is_string($element)) {
            return $element;
        }

        if (!$element->id) {
            return null;
        }

        return $element::class . ':' . $element->id . ':' . $element->siteId;
    }
}
