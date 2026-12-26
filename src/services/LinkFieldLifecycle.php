<?php
namespace verbb\hyper\services;

use verbb\hyper\base\Link;
use verbb\hyper\base\LinkInterface;
use verbb\hyper\fields\HyperField;
use verbb\hyper\helpers\CpInputContext;
use verbb\hyper\helpers\VizyBlocks;
use verbb\hyper\models\LinkCollectionInterface;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\conditions\ElementCondition;
use craft\errors\FsObjectNotFoundException;
use craft\fields\Assets;
use craft\fields\ContentBlock;
use craft\fields\Matrix;

use RuntimeException;
use WeakMap;
use yii\web\ForbiddenHttpException;

class LinkFieldLifecycle
{
    // Static Methods
    // =========================================================================

    public static function validateUploads(LinkCollectionInterface $links, ElementInterface $owner): void
    {
        if (!CpInputContext::isEditorRequest()) {
            return;
        }

        self::_pendingUploads($links, $owner, true);
    }

    public static function finalizeUploads(LinkCollectionInterface $links, ElementInterface $owner): void
    {
        $pending = self::_pendingUploads($links, $owner);

        foreach ($pending as [$asset, , , $folder]) {
            if (!$folder) {
                continue;
            }

            $asset->avoidFilenameConflicts = true;

            try {
                $moved = Craft::$app->getAssets()->moveAsset($asset, $folder);
            } catch (FsObjectNotFoundException $e) {
                // As Craft's own Assets field does, don't fail the save over a temporary
                // file that's already gone, such as one cleared from runtime storage.
                Craft::warning('Couldn’t finalize a Hyper asset upload because the file doesn’t exist: ' . $e->getMessage(), __METHOD__);
                Craft::$app->getErrorHandler()->logException($e);

                continue;
            }

            if (!$moved) {
                throw new RuntimeException('Unable to finalize a Hyper asset upload.');
            }
        }
    }

    private static function _pendingUploads(LinkCollectionInterface $links, ElementInterface $owner, bool $beforeSave = false): array
    {
        if ($owner->getIsRevision() || $owner->propagating) {
            return [];
        }

        $pending = [];

        foreach ($links->getLinks() as $link) {
            if ($link instanceof LinkInterface) {
                self::_collectElementUploads($link, $owner, $pending);
            }
        }

        $pending = self::_withoutStoredUploadsEditorCannotFinalize($links, $owner, $pending, $beforeSave);
        self::_assertUploadsAllowed($pending);

        return $pending;
    }

    /**
     * Content saved before Hyper finalized uploads in nested Content Blocks and Neo blocks can
     * store a temporary file the current editor can't finalize, such as another user's upload, or
     * their own after they lost permission to save to its volume. A control panel save leaves such
     * a file where it is, as those saves always did, rather than rejecting the save. A save by
     * someone who can finalize it, or a console resave, still moves it, and newly selected
     * temporary files are still checked. Stored selections are read before the save, because
     * afterwards every selection is stored.
     */
    private static function _withoutStoredUploadsEditorCannotFinalize(LinkCollectionInterface $links, ElementInterface $owner, array $pending, bool $beforeSave): array
    {
        if (!$pending || !CpInputContext::isEditorRequest()) {
            return $pending;
        }

        self::$_storedUploadsEditorCannotFinalize ??= new WeakMap();

        if ($beforeSave) {
            $field = null;

            foreach ($links->getLinks() as $link) {
                if ($link instanceof Link && $link->field) {
                    $field = $link->field;

                    break;
                }
            }

            $isStored = $field ? CpInputContext::storedSelections($field, $owner) : null;
            $kept = [];

            // Only a file that fails a check is looked up in stored content, so ordinary new uploads cost nothing extra.
            // A newly selected file that fails is still rejected by the caller's own check.
            foreach ($pending as $upload) {
                try {
                    self::_assertUploadsAllowed([$upload]);
                } catch (ForbiddenHttpException) {
                    if ($isStored && $isStored($upload[0])) {
                        $kept[$upload[0]->id] = true;
                    }
                }
            }

            self::$_storedUploadsEditorCannotFinalize[$links] = $kept;
        }

        $kept = self::$_storedUploadsEditorCannotFinalize[$links] ?? [];

        return array_values(array_filter($pending, static fn(array $upload): bool => !isset($kept[$upload[0]->id])));
    }

    private static function _collectElementUploads(ElementInterface $element, ElementInterface $owner, array &$pending): void
    {
        $assets = Craft::$app->getAssets();

        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if ($field instanceof Matrix || (class_exists(\benf\neo\Field::class) && $field instanceof \benf\neo\Field)) {
                foreach ($element->getFieldValue($field->handle)->all() as $nested) {
                    self::_collectElementUploads($nested, $owner, $pending);
                }
            } elseif ($field instanceof ContentBlock) {
                // Hyper cancels saves of Content Blocks owned by links, so Craft's own
                // Assets field never moves their uploads. Collect them with the link's.
                $block = $element->getFieldValue($field->handle);

                if ($block instanceof ElementInterface) {
                    self::_collectElementUploads($block, $owner, $pending);
                }
            } elseif ($field instanceof HyperField) {
                $nested = $element->getFieldValue($field->handle);

                if ($nested instanceof LinkCollectionInterface) {
                    foreach ($nested->getLinks() as $link) {
                        if ($link instanceof LinkInterface) {
                            self::_collectElementUploads($link, $owner, $pending);
                        }
                    }
                }
            } elseif (VizyBlocks::isVizyField($field)) {
                $value = $element->getFieldValue($field->handle);

                if ($value instanceof \verbb\vizy\models\NodeCollection) {
                    self::_collectVizyUploads($value->getNodes(), $element, $owner, $pending);
                } elseif ($value instanceof \verbb\vizy\document\VizyDocument) {
                    foreach (VizyBlocks::getBlockElements($value) as $block) {
                        self::_collectElementUploads($block, $owner, $pending);
                    }
                }
            } elseif ($field instanceof Assets) {
                $selected = $element->getFieldValue($field->handle)->all();
                $temporary = array_filter($selected, static fn($asset) => $asset instanceof Asset && $asset->volumeId === null);

                if (!$temporary) {
                    continue;
                }

                // Links are JSON values, not saved Craft elements. Calling the field's
                // afterElementSave would write relations using a synthetic/null owner ID.
                // Finalize only its uploaded files, through Craft's public storage APIs.
                $folder = $assets->getFolderById($field->resolveDynamicPathToFolderId($element));

                // Content Blocks in links are never saved, so they have no ID or UID of their own
                // for a dynamic subpath. Resolve it against the nearest element above them that has
                // one, such as the link or a Matrix or Neo row.
                $source = $element;

                while (!$folder?->volumeId && $source instanceof ContentBlockElement && ($source = $source->getOwner())) {
                    $folder = $assets->getFolderById($field->resolveDynamicPathToFolderId($source));
                }

                if (!$folder?->volumeId) {
                    if ($owner->getIsDraft()) {
                        foreach ($temporary as $asset) {
                            $pending[] = [$asset, $field, $element, null];
                        }

                        continue;
                    }

                    throw new RuntimeException('A Hyper asset upload folder could not be resolved. Use a stable link value such as {uid}, rather than a link element {id}.');
                }

                foreach ($temporary as $asset) {
                    $pending[] = [$asset, $field, $element, $folder];
                }
            }
        }
    }

    private static function _assertUploadsAllowed(array $pending): void
    {
        // The web installer saves project config elements before any user exists.
        if (!$pending || !CpInputContext::isEditorRequest()) {
            return;
        }

        $userSession = Craft::$app->getUser();
        $identity = $userSession->getIdentity();

        if (!$identity) {
            throw new ForbiddenHttpException('User is not authorized to finalize a selected temporary asset.');
        }

        $temporaryFolder = Craft::$app->getAssets()->getUserTemporaryUploadFolder($identity);

        foreach ($pending as [$asset, $field, $element, $folder]) {
            if ($asset->folderId !== $temporaryFolder->id || $asset->uploaderId !== $identity->id) {
                throw new ForbiddenHttpException('User is not authorized to finalize a selected temporary asset.');
            }

            if (!$field->allowUploads
                || ($field->restrictFiles && !in_array($asset->kind, $field->allowedKinds ?? [], true))) {
                throw new ForbiddenHttpException('The selected temporary asset is not permitted by this Assets field.');
            }

            $selectionCondition = $field->getSelectionCondition();

            if ($selectionCondition && $folder) {
                $selectionCondition = clone $selectionCondition;
                $prospectiveAsset = clone $asset;
                $prospectiveAsset->setVolumeId($folder->volumeId);
                $prospectiveAsset->folderId = $folder->id;

                if ($selectionCondition instanceof ElementCondition) {
                    $selectionCondition->referenceElement = $element;
                }

                if (!$selectionCondition->matchElement($prospectiveAsset)) {
                    throw new ForbiddenHttpException('The selected temporary asset is not permitted by this Assets field.');
                }
            }

            if ($folder && !$userSession->checkPermission('saveAssets:' . $folder->getVolume()->uid)) {
                throw new ForbiddenHttpException('User is not authorized to save an asset to the resolved upload location.');
            }
        }
    }

    private static function _collectVizyUploads(array $nodes, ElementInterface $element, ElementInterface $owner, array &$pending): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof \verbb\vizy\nodes\VizyBlock) {
                $block = $node->getBlockElement($element);

                // Vizy reads stored layout UIDs through the node; its synthetic
                // element can still have only handle-keyed values.
                foreach ($block->getFieldLayout()?->getCustomFields() ?? [] as $field) {
                    if ($field instanceof Assets || $field instanceof Matrix || $field instanceof HyperField || $field instanceof \verbb\vizy\fields\VizyField) {
                        $block->setFieldValue($field->handle, $node->getFieldValue($field->handle));
                    }
                }

                self::_collectElementUploads($block, $owner, $pending);
            }

            self::_collectVizyUploads($node->getContent(), $element, $owner, $pending);
        }
    }


    // Properties
    // =========================================================================

    // Stored temporary uploads the current editor can't finalize, which a control panel save leaves in place, by link collection.
    private static ?WeakMap $_storedUploadsEditorCannotFinalize = null;

}
