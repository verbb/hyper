<?php
namespace verbb\hyper\links;

use verbb\hyper\base\ElementLink;

use Craft;
use craft\elements\User as UserElement;
use craft\elements\conditions\ElementConditionInterface;

class User extends ElementLink
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('app', 'User');
    }

    public static function elementType(): string
    {
        return UserElement::class;
    }

    public static function supportsUriSelectorCriteria(): bool
    {
        return false;
    }


    // Public Methods
    // =========================================================================

    public function getInputCriteria(): array
    {
        $criteria = parent::getInputCriteria();
        $user = Craft::$app->getUser()->getIdentity();

        // User queries have no "editable" criterion. Without viewUsers, the only user someone can view
        // is themselves, so offer just them rather than users the link's save check would refuse.
        if (!Craft::$app->getRequest()->getIsConsoleRequest() && !$user?->can('viewUsers')) {
            $criteria['id'] = $user?->id ?? 0;
        }

        return $criteria;
    }


    // Protected Methods
    // =========================================================================

    protected function createSelectionCondition(): ?ElementConditionInterface
    {
        $condition = UserElement::createCondition();
        $condition->queryParams = ['group', 'groupId'];

        return $condition;
    }
}
