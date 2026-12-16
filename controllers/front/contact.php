<?php

/**
 * 2019-2023 Team Ever
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 *  @author    Team Ever <https://www.team-ever.com/>
 *  @copyright 2019-2023 Team Ever
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
 */

use Everblock\Tools\Service\EverblockSignedToken;
use Everblock\Tools\Service\EverblockUploadGuard;

if (!defined('_PS_VERSION_')) {
    exit;
}

class EverblockcontactModuleFrontController extends ModuleFrontController
{
    /**
     * Fallback whitelist, identical to the values written at installation. Used when the shop
     * configuration is empty so the check can never end up disabled.
     */
    public const DEFAULT_ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

    public function initContent()
    {
        $this->ajax = true;
        return $this->formProcess();
    }

    protected function formProcess()
    {
        // Token CSRF securise, lie a la session.
        $validToken = Tools::getToken();
        $submittedToken = Tools::getValue('token');

        if (!$submittedToken || $submittedToken !== $validToken) {
            return $this->terminateWithResponse($this->translate('Invalid security token.'));
        }

        // Recuperation du formulaire.
        $formData = Tools::getAllValues();

        // Si vide ou si erreurs.
        if (sizeof($this->context->controller->errors)) {
            return $this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/error.tpl');
        }

        // Hook avant traitement.
        Hook::exec('actionContactFormSubmitBefore', ['formData' => &$formData]);

        // Si erreurs existantes (dont un refus anti-spam ajouté dans le hook) : la modale les affiche.
        if (empty($formData) || sizeof($this->context->controller->errors)) {
            $this->context->smarty->assign('everblock_errors', array_values(array_unique($this->context->controller->errors)));
            $response = $this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/error.tpl');
            return $this->terminateWithResponse($response);
        }

        // Contenu du message HTML.
        $messageContent = '';
        // Paramètres techniques (routage du contrôleur, langue) : jamais dans l'e-mail.
        $excludedKeys = ['token', 'everHide', 'submit', 'action', 'fc', 'module', 'controller', 'isolang', 'id_lang', 'ajax'];

        foreach ($formData as $key => $value) {
            if (in_array($key, $excludedKeys)) {
                continue;
            }

            $key = htmlspecialchars(str_replace('_', ' ', $key));
            if (is_array($value)) {
                $messageContent .= '<p><strong>' . $key . ':</strong><br>';
                // Nested arrays (a[b][c]=x) used to reach htmlspecialchars() and end in a 500.
                array_walk_recursive($value, function ($item) use (&$messageContent) {
                    $messageContent .= '  - ' . htmlspecialchars((string) $item) . '<br>';
                });
                $messageContent .= '</p>';
            } else {
                $messageContent .= '<p><strong>' . $key . ':</strong> ' . htmlspecialchars((string) $value) . '</p>';
            }
        }

        // Si le contenu est vide, pas de message a envoyer.
        if (trim(strip_tags($messageContent)) === '') {
            return $this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/error.tpl');
        }

        // Infos client.
        $messageContent .= '<p><strong>' . $this->translate('Client IP:') . '</strong> ' . Tools::getRemoteAddr() . '</p>';
        $messageContent .= '<p><strong>' . $this->translate('Client browser:') . '</strong> ' . Tools::getUserBrowser() . '</p>';
        $messageContent .= '<p><strong>' . $this->translate('Client platform:') . '</strong> ' . Tools::getUserPlatform() . '</p>';

        // Pieces jointes.
        $attachments = [];
        $maxFileSize = (int) Configuration::get('EVERBLOCK_CONTACT_MAX_UPLOAD_SIZE');
        $allowedExtensions = $this->getConfigurationList('EVERBLOCK_CONTACT_ALLOWED_EXTENSIONS');
        if (empty($allowedExtensions)) {
            // Fail closed: an empty configuration used to skip the extension check entirely,
            // so an anonymous visitor could attach any file type.
            $allowedExtensions = self::DEFAULT_ALLOWED_EXTENSIONS;
        }
        $allowedMimeTypes = $this->getConfigurationList('EVERBLOCK_CONTACT_ALLOWED_MIME_TYPES', false);
        $uploadError = false;

        foreach ($_FILES as $fileKey => $fileData) {
            if (empty($fileData['name']) || empty($fileData['tmp_name'])) {
                continue;
            }

            if (!$this->isUploadedFile($fileData['tmp_name'])) {
                continue;
            }

            $fileSize = isset($fileData['size']) ? (int) $fileData['size'] : 0;
            if ($maxFileSize > 0 && $fileSize > $maxFileSize) {
                $uploadError = true;
                $this->context->controller->errors[] = $this->translate('The uploaded file exceeds the allowed size.');
                PrestaShopLogger::addLog(
                    sprintf(
                        'Everblock contact: rejected "%s" because it exceeds the size limit (%d bytes > %d bytes).',
                        $fileData['name'],
                        $fileSize,
                        $maxFileSize
                    ),
                    3
                );
                break;
            }

            $extension = (string) Tools::strtolower(
                (string) pathinfo(basename(str_replace('\\', '/', (string) $fileData['name'])), PATHINFO_EXTENSION)
            );
            if (!in_array($extension, $allowedExtensions, true)
                || EverblockUploadGuard::isForbiddenExtension($extension)
            ) {
                $uploadError = true;
                $this->context->controller->errors[] = $this->translate('The uploaded file type is not allowed.');
                PrestaShopLogger::addLog(
                    sprintf(
                        'Everblock contact: rejected "%s" because the extension "%s" is not allowed.',
                        $fileData['name'],
                        $extension ?: 'none'
                    ),
                    3
                );
                break;
            }

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? finfo_file($finfo, $fileData['tmp_name']) : null;
            if ($finfo) {
                finfo_close($finfo);
            }

            if (!empty($allowedMimeTypes) && (!is_string($mime) || !in_array($mime, $allowedMimeTypes, true))) {
                $uploadError = true;
                $this->context->controller->errors[] = $this->translate('The uploaded file type is not allowed.');
                PrestaShopLogger::addLog(
                    sprintf(
                        'Everblock contact: rejected "%s" because the MIME type "%s" is not allowed.',
                        $fileData['name'],
                        $mime ?: 'unknown'
                    ),
                    3
                );
                break;
            }

            // The attachment name ends up in MIME headers: strip any path segment and any
            // control character before handing it to Mail::send().
            $attachmentName = EverblockUploadGuard::buildSafeFileName(
                (string) $fileData['name'],
                $extension,
                'attachment'
            );

            $attachments[] = [
                'content' => Tools::file_get_contents($fileData['tmp_name']),
                'name' => $attachmentName,
                'mime' => $mime ?: (isset($fileData['type']) ? $fileData['type'] : 'application/octet-stream'),
            ];
        }

        if ($uploadError) {
            $this->context->smarty->assign('everblock_errors', array_values(array_unique($this->context->controller->errors)));
            $response = $this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/error.tpl');
            return $this->terminateWithResponse($response);
        }

        // Destinataires.
        $mailSubject = $this->translate('New form submitted');
        $mailRecipient = Configuration::get('PS_SHOP_EMAIL');

        if ($everHideValue = Tools::getValue('everHide')) {
            $mailList = [];

            if (strpos($everHideValue, '::') !== false) {
                list($encodedRecipients, $signature) = explode('::', $everHideValue, 2);
                $decodedRecipients = base64_decode($encodedRecipients, true);

                if ($decodedRecipients !== false && $signature !== '') {
                    if (EverblockSignedToken::verifyValue(
                        'contact_recipients',
                        $decodedRecipients . '|' . (int) $this->context->shop->id,
                        (string) $signature
                    )) {
                        $mailList = array_filter(array_map('trim', explode(',', $decodedRecipients)));
                    }
                }
            }

            $validMails = array_values(array_unique(array_filter($mailList, function ($email) {
                return Validate::isEmail($email);
            })));

            if (!empty($validMails)) {
                $mailRecipient = $validMails;
            }
        }

        $mailSender = Configuration::get('PS_SHOP_EMAIL');
        $templateVars = [
            '{shop_name}' => Configuration::get('PS_SHOP_NAME'),
            '{shop_logo}' => _PS_IMG_DIR_ . Configuration::get('PS_LOGO', null, null, (int) $this->context->shop->id),
            '{message}' => $messageContent,
        ];
        $mailFolder = _PS_MODULE_DIR_ . $this->module->name . '/mails/';
        $mailTemplateName = 'evercontact';

        try {
            $allSent = true;
            if (is_array($mailRecipient)) {
                foreach ($mailRecipient as $recipient) {
                    if (!$this->sendMail(
                        (int) $this->context->language->id,
                        $mailTemplateName,
                        $mailSubject,
                        $templateVars,
                        $recipient,
                        null,
                        $mailSender,
                        null,
                        !empty($attachments) ? $attachments : null,
                        null,
                        $mailFolder
                    )) {
                        $allSent = false;
                        break;
                    }
                }
            } else {
                $allSent = $this->sendMail(
                    (int) $this->context->language->id,
                    $mailTemplateName,
                    $mailSubject,
                    $templateVars,
                    $mailRecipient,
                    null,
                    $mailSender,
                    null,
                    !empty($attachments) ? $attachments : null,
                    null,
                    $mailFolder
                );
            }

            $template = $allSent ? 'success.tpl' : 'error.tpl';
        } catch (Exception $e) {
            PrestaShopLogger::addLog($e->getMessage());
            $template = 'error.tpl';
        }

        return $this->terminateWithResponse($this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/' . $template));
    }

    protected function getConfigurationList($key, $lowercase = true)
    {
        $rawValue = Configuration::get($key);
        if (empty($rawValue)) {
            return [];
        }

        $decoded = json_decode($rawValue, true);
        if (is_array($decoded)) {
            $list = $decoded;
        } else {
            $list = array_map('trim', explode(',', (string) $rawValue));
        }

        $list = array_filter($list, function ($value) {
            return $value !== '' && $value !== null;
        });

        if ($lowercase) {
            $list = array_map('strtolower', $list);
        }

        return array_values($list);
    }

    protected function terminateWithResponse($response)
    {
        die($response);
    }

    protected function sendMail($idLanguage, $template, $subject, $templateVars, $to, $toName = null, $from = null, $fromName = null, $attachments = null, $modeSMTP = null, $templatePath = _PS_MAIL_DIR_, $die = false, $idShop = null)
    {
        return Mail::send(
            $idLanguage,
            $template,
            $subject,
            $templateVars,
            $to,
            $toName,
            $from,
            $fromName,
            $attachments,
            $modeSMTP,
            $templatePath,
            $die,
            $idShop
        );
    }

    protected function isUploadedFile($tmpName)
    {
        return is_uploaded_file($tmpName);
    }

    protected function translate(string $message, array $parameters = []): string
    {
        return $this->context->getTranslator()->trans($message, $parameters, 'Modules.Everblock.Contact');
    }
}
