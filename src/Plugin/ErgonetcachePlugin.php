<?php
/**
 * @package     Joomla.Plugin
 * @subpackage  System.ergonetcache
 *
 * @copyright   (C) 2025 Ergonet srl <info@ergonet.it>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Ergonet\Plugin\System\Ergonetcache\Plugin;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\User\UserHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Router\Route;
use Joomla\Component\Content\Site\Helper\RouteHelper;
use Joomla\CMS\Application\SiteApplication;
use Joomla\Registry\Registry;

/**
 * Joomla plugin for Ergonet Cache.
 *
 * @since  2.0
 */
class ErgonetcachePlugin extends CMSPlugin
{
    /**
     * Load the language file on instantiation
     *
     * @var    boolean
     * @since  2.0
     */
    protected $autoloadLanguage = true;

    /**
     * The constructor
     *
     * @param   DispatcherInterface  &$subject  The object to observe
     * @param   array                $config    An optional associative array of configuration settings.
     *
     * @since   2.0
     */
    public function __construct(&$subject, $config = array())
    {
        $app = Factory::getApplication();

        if ($app->isClient('site')) {
            // Set the header based on user login status
            if ($app->getIdentity()->guest) {
                $app->setHeader('X-Logged-In', 'False', true);
            } else {
                $app->setHeader('X-Logged-In', 'True', true);
            }
        }

        parent::__construct($subject, $config);
    }

    /**
     * After content is saved, purge the Varnish cache
     *
     * @param   string   $context  The context of the content being passed to the plugin
     * @param   object   $article  The article object
     * @param   boolean  $isNew    If the content is just about to be created
     *
     * @return  boolean   true if function not needed to be executed
     *
     * @since   2.0
     */
    public function onContentAfterSave($context, $article, $isNew)
    {
        // Check if we're working with a content article
        if (!is_a($article, 'Joomla\CMS\Table\Content')) {
            return true;
        }

        $rootURL = rtrim(Uri::base(), '/');
        $subpathURL = Uri::base(true);
        if (!empty($subpathURL) && ($subpathURL != '/')) {
            $rootURL = substr($rootURL, 0, -1 * strlen($subpathURL));
        }

        try {
            // Get site application
            $app = $this->getApplication();

            // Ensure we're using correct router for site
            if ($app->isClient('administrator')) {
                $app = Factory::getContainer()->get(SiteApplication::class);
            }

            // Build URLs for purging - handle both SEF and non-SEF
            $urlsToPurge = array();

            // Get the article route (query string format)
            $articleRoute = RouteHelper::getArticleRoute($article->id . ':' . $article->alias, $article->catid);

            // Build the proper article URL manually
            $articleUrl = '/index.php/component/content/article/' . $article->alias;
            if (!empty($article->catid)) {
                $articleUrl .= '?catid=' . $article->catid;
            }

            // Add URL with index.php (for non-rewrite)
            $urlsToPurge[] = $rootURL . $articleUrl;
            $urlsToPurge[] = str_replace('://', '://www.', $rootURL . $articleUrl);

            // Add URL without index.php (for URL rewrite)
            $rewriteUrl = str_replace('/index.php', '', $articleUrl);
            $urlsToPurge[] = $rootURL . $rewriteUrl;
            $urlsToPurge[] = str_replace('://', '://www.', $rootURL . $rewriteUrl);

            // Also add the query string version for full compatibility
            $queryString = str_replace('index.php?', '', $articleRoute);
            $queryUrl = '/index.php?' . $queryString;
            $urlsToPurge[] = $rootURL . $queryUrl;
            $urlsToPurge[] = str_replace('://', '://www.', $rootURL . $queryUrl);

            // Always purge homepage
            $urlsToPurge[] = $rootURL;
            $urlsToPurge[] = str_replace('://', '://www.', $rootURL);

            // Debug: log the URLs being purged
            $app->enqueueMessage('URLs being purged: ' . implode(', ', array_unique($urlsToPurge)), 'notice');

            // Purge all URLs
            foreach (array_unique($urlsToPurge) as $url) {
                $this->execCachePurge($url);
            }

            // Show a message
            $app->enqueueMessage('Aggiornamento della cache Ergonet avvenuto correttamente.');

        } catch (\Exception $e) {
            // Log error rather than fail
            $this->getApplication()->enqueueMessage('Error purging Ergonet cache: ' . $e->getMessage(), 'error');
        }

        return true;
    }

    /**
     * After user login, set a cookie
     *
     * @param   array  $options  Array of options
     *
     * @return  boolean  True on success
     *
     * @since   2.0
     */
    public function onUserAfterLogin($options)
    {
        $app = $this->getApplication();

        // Get plugin parameters
        $cookie = $this->params->get('cookie_lifetime', 60);
        $lifetime = $cookie * 24 * 60 * 60;
        $token = UserHelper::genRandomPassword(16);

        // Set the cookie
        $app->getInput()->cookie->set("joomla_logged_in", $token, [
            'expires' => time() + $lifetime,
            'path' => '/',
            'secure' => $app->isHttpsForced(),
        ]);

        return true;
    }

    /**
     * After user logout, remove the cookie
     *
     * @param   array  $options  Array of options
     *
     * @return  boolean  True on success
     *
     * @since   2.0
     */
    public function onUserAfterLogout($options)
    {
        $app = $this->getApplication();

        // Remove the cookie
        $app->getInput()->cookie->set("joomla_logged_in", '', [
            'expires' => time() - 3600,
            'path' => '/',
            'secure' => $app->isHttpsForced(),
        ]);

        return true;
    }

    /**
     * Add toolbar button before rendering
     *
     * @return  void
     *
     * @since   2.0
     */
    public function onBeforeRender()
    {
        $app = $this->getApplication();

        // Only add button in administrator
        if (!$app->isClient('administrator')) {
            return;
        }

        // Check if user has sufficient permissions
        $user = $app->getIdentity();
        if (!$user || !$user->authorise('core.admin')) {
            return;
        }


        // Add CSS and JS for the button
        $doc = $app->getDocument();

        // Add custom CSS
        $css = '
        .btn-varnish-purge {
            background: #dc3545 !important;
            border-color: #dc3545 !important;
            color: white !important;
            margin-left: 10px;
        }
        .btn-varnish-purge:hover {
            background: #c82333 !important;
            border-color: #bd2130 !important;
        }';
        $doc->addStyleDeclaration($css);

        // Add JavaScript
        $js = '
        document.addEventListener("DOMContentLoaded", function() {
            // Find the toolbar
            var toolbar = document.querySelector(".subhead, .page-title, .toolbar");
            if (!toolbar) {
                toolbar = document.querySelector("header .container-fluid");
            }
            
            if (toolbar) {
                // Create the button
                var button = document.createElement("button");
                button.className = "btn btn-danger btn-varnish-purge";
                button.innerHTML = "<i class=\"fas fa-trash\"></i> Svuota Ergonet Cache";
                button.onclick = function() {
                    if (confirm("Sei sicuro di voler svuotare tutta la cache Ergonet?")) {
                        var xhr = new XMLHttpRequest();
                        xhr.open("POST", "index.php?option=com_ajax&group=system&plugin=ergonetcache&method=purgeall&format=json", true);
                        xhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
                        xhr.onreadystatechange = function() {
                            if (xhr.readyState === 4) {
                                if (xhr.status === 200) {
                                    Joomla.renderMessages({"success": ["Cache Ergonet svuotata con successo!"]});
                                } else {
                                    Joomla.renderMessages({"error": ["Errore durante la cancellazione della cache"]});
                                }
                            }
                        };
                        xhr.send("' . \Joomla\CMS\Session\Session::getFormToken() . '=1");
                    }
                };
                
                // Append to toolbar
                toolbar.appendChild(button);
            }
        });';
        $doc->addScriptDeclaration($js);
    }

    /**
     * Handle AJAX request for purging all cache
     *
     * @return  array
     *
     * @since   2.0
     */
    public function onAjaxErgonetcache()
    {
        $app = $this->getApplication();
        $input = $app->getInput();

        // Check if this is the purgeall method
        $method = $input->get('method');
        if ($method !== 'purgeall') {
            throw new \Exception('Invalid method', 400);
        }

        // Check user permissions
        $user = $app->getIdentity();
        if (!$user || !$user->authorise('core.admin')) {
            throw new \Exception('Access denied', 403);
        }

        // Check token
        if (!\Joomla\CMS\Session\Session::checkToken()) {
            throw new \Exception('Invalid token', 403);
        }

        try {
            $rootURL = rtrim(\Joomla\CMS\Uri\Uri::base(), '/');
            $subpathURL = \Joomla\CMS\Uri\Uri::base(true);
            if (!empty($subpathURL) && ($subpathURL != '/')) {
                $rootURL = substr($rootURL, 0, -1 * strlen($subpathURL));
            }

            // Purge entire site
            $this->execCachePurge($rootURL . '/*');
            $this->execCachePurge(str_replace('://', '://www.', $rootURL) . '/*');
            $this->execCachePurge($rootURL . '/.*');
            $this->execCachePurge(str_replace('://', '://www.', $rootURL) . '/.*');


        } catch (\Exception $e) {
            throw new \Exception('Errore durante la cancellazione della cache: ' . $e->getMessage(), 500);
        }

        return [
            'success' => true,
            'message' => 'Cache Ergonet svuotata con successo!'
        ];
    }

    /**
     * Execute cache purge on a URL
     *
     * @param   string  $url  The URL to purge
     *
     * @return  boolean  True on success
     *
     * @since   2.0
     */
    protected function execCachePurge($url)
    {
        $urlFormatted = $this->getUrl($url);

        // Use cURL to send PURGE request
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_USERAGENT, 'joomla_purgeCache');
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, "PURGE");
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_HTTPHEADER, array('Host: ' . $urlFormatted['hostname']));
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($curl, CURLOPT_URL, $urlFormatted['url']);
        $response = curl_exec($curl);
        curl_close($curl);

        return true;
    }

    /**
     * Format URL for purging
     *
     * @param   string  $url  The URL to format
     *
     * @return  array   Formatted URL info
     *
     * @since   2.0
     */
    private function getUrl($url)
    {
        $parsedUrl = parse_url($url);
        $hostname = $parsedUrl['host'];
        $address = gethostbyname($hostname);
        $url = $parsedUrl['scheme'] . '://' . $address;

        if (isset($parsedUrl['port'])) {
            $url .= ':' . $parsedUrl['port'];
        }

        if (isset($parsedUrl['path'])) {
            $url .= $parsedUrl['path'];
        }

        if (isset($parsedUrl['query'])) {
            $url .= '?' . $parsedUrl['query'];
        }

        if (isset($parsedUrl['fragment'])) {
            $url .= '#' . $parsedUrl['fragment'];
        }

        return array(
            'url' => $url,
            'hostname' => $hostname
        );
    }
}
