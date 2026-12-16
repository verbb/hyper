<?php
namespace verbb\hyper\gql\resolvers;

use verbb\hyper\Hyper;
use verbb\hyper\base\LinkInterface;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\elements\User;
use craft\gql\GqlEntityRegistry;
use craft\helpers\Gql;

use Throwable;

use GraphQL\Type\Definition\ResolveInfo;

class LinkedElement
{
    // Static Methods
    // =========================================================================

    public static function resolve(LinkInterface $link): ?ElementInterface
    {
        $element = $link->getElement();

        if (!$element) {
            return null;
        }

        // Shared entry/user GraphQL types do not imply access to every instance.
        // Inspect scope on the primed element without introducing a per-link entry query.
        $allowed = Gql::extractAllowedEntitiesFromSchema('read');

        if ($element::isLocalized() && isset($allowed['sites']) && !in_array($element->getSite()->uid, $allowed['sites'], true)) {
            return null;
        }

        if ($element instanceof Entry) {
            $scope = $element->sectionId ? 'sections' : 'nestedentryfields';
            $uid = $element->sectionId ? $element->getSection()?->uid : $element->getField()?->uid;

            if (!$uid || !in_array($uid, $allowed[$scope] ?? [], true)) {
                return null;
            }

            return self::_isViewableBySchemaUser($element) ? $element : null;
        }

        if ($element instanceof Asset) {
            return self::_isViewableBySchemaUser($element) ? $element : null;
        }

        if ($element instanceof User) {
            $groups = $allowed['usergroups'] ?? [];

            if (in_array('everyone', $groups, true)) {
                return $element;
            }

            // A schema that grants no user groups allows no users, so there's nothing to look up.
            if (!$groups) {
                return null;
            }

            Hyper::$plugin->getLinkRelations()->loadLinkedUserGroups($element);

            foreach ($element->getGroups() as $group) {
                if (in_array($group->uid, $groups, true)) {
                    return $element;
                }
            }

            return null;
        }

        // Other element types use container-specific GraphQL types and Craft's type gate.
        return $element;
    }

    public static function isLinkAllowed(LinkInterface $link, ResolveInfo $resolveInfo): bool
    {
        if (!$link->isElement()) {
            return true;
        }

        $element = self::resolve($link);

        if (!$element) {
            return false;
        }

        try {
            $typeName = GqlEntityRegistry::prefixTypeName($element->getGqlTypeName());

            return $resolveInfo->schema->getType($typeName) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private static function _isViewableBySchemaUser(ElementInterface $element): bool
    {
        // Craft 5.12+ limits entries and assets for user-authenticated schemas to those the user can view, and
        // decides nested entries through their owner. Token and public schemas have no user, so they aren't filtered.
        $user = method_exists(Gql::class, 'getSchemaUser') ? Gql::getSchemaUser() : null;

        return !$user || Craft::$app->getElements()->canView($element, $user);
    }
}
