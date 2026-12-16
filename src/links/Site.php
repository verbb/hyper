<?php
namespace verbb\hyper\links;

use verbb\hyper\base\Link;

use Craft;
use craft\errors\SiteNotFoundException;
use craft\models\Site as SiteModel;

class Site extends Link
{
    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('hyper', 'Site');
    }


    // Properties
    // =========================================================================

    public string|array|null $sites = '*';


    // Public Methods
    // =========================================================================

    public function getSettingsConfig(): array
    {
        $values = parent::getSettingsConfig();
        $values['sites'] = $this->sites;

        return $values;
    }

    public function getSiteOptions(): array
    {
        // Leading empty option so the first site is not falsely selected in the browser.
        $options = [
            [
                'label' => Craft::t('hyper', 'Select a site'),
                'value' => '',
            ],
        ];

        $sites = [];

        if (!$this->sites || $this->sites === '*') {
            $sites = Craft::$app->getSites()->getAllSites();
        } else {
            if (is_array($this->sites)) {
                foreach ($this->sites as $siteUid) {
                    if ($siteUid) {
                        try {
                            $sites[] = Craft::$app->getSites()->getSiteByUid($siteUid);
                        } catch (SiteNotFoundException) {
                            // Stale settings can outlive a removed site.
                        }
                    }
                }
            }
        }

        $siteOptions = [];

        foreach ($sites as $site) {
            if ($site->hasUrls) {
                $siteOptions[] = [
                    'label' => $site->name,
                    'value' => $site->uid,
                ];
            }
        }

        // Sort alphabetically by label
        usort($siteOptions, function($a, $b) {
            return strcmp($a['label'], $b['label']);
        });

        return array_merge($options, $siteOptions);
    }

    public function getLinkUrl(): ?string
    {
        if ($site = $this->getLinkSite()) {
            return $site->getBaseUrl();
        }

        return null;
    }

    public function getLinkText(): ?string
    {
        // Authored values and layout defaults precede destination metadata.
        if (($text = parent::getLinkText()) !== null) {
            return $text;
        }

        if ($site = $this->getLinkSite()) {
            return $site->name;
        }

        return null;
    }

    public function getLinkSite(): ?SiteModel
    {
        $uid = $this->_linkSiteUid();

        if ($uid === null) {
            return null;
        }

        try {
            return Craft::$app->getSites()->getSiteByUid($uid);
        } catch (SiteNotFoundException) {
            // Retain the saved reference while its destination is unavailable.
            return null;
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        $rules[] = [['sites'], 'required', 'when' => function($model) {
            return $model->enabled;
        }];

        return $rules;
    }


    // Private Methods
    // =========================================================================

    private function _linkSiteUid(): ?string
    {
        $uid = $this->linkValue;

        // Element-select style payloads wrap the UID in a list, as `Link::getLinkUrl()` also allows.
        if (is_array($uid) && array_is_list($uid)) {
            $uid = $uid[0] ?? null;
        }

        return is_string($uid) && $uid !== '' ? $uid : null;
    }
}
