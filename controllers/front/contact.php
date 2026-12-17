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

use Everblock\Tools\ContactForm\ConsentCapture;
use Everblock\Tools\ContactForm\FormIdentity;
use Everblock\Tools\ContactForm\MailBodyBuilder;
use Everblock\Tools\ContactForm\SpamGuard;
use Everblock\Tools\ContactForm\SubmissionRecorder;
use Everblock\Tools\ContactForm\SubmissionRepository;
use Everblock\Tools\Repository\RepositoryProvider;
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

        // Anti-spam integre : champ piege, delai minimal, limite par IP (avant le hook actionContactFormSubmitBefore).
        $spamVerdict = $this->spamVerdict($formData);
        if ($spamVerdict === SpamGuard::RESULT_TRAP) {
            // Reponse de succes identique au cas normal, sans e-mail ni stockage.
            return $this->terminateWithResponse($this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/success.tpl'));
        }
        if ($spamVerdict !== SpamGuard::RESULT_OK) {
            $message = $spamVerdict === SpamGuard::RESULT_TOO_FAST
                ? $this->translate('Please take a moment before sending the form.')
                : $this->translate('Too many messages sent, please try again later.');
            $this->context->smarty->assign('everblock_errors', [$message]);

            return $this->terminateWithResponse($this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/error.tpl'));
        }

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

        // Consentement : le formulaire signe dit quelle case il portait ; le POST dit seulement si elle est cochee.
        $postedIdentity = isset($formData['everform']) && is_string($formData['everform']) ? $formData['everform'] : null;
        $consentResult = ConsentCapture::capture(
            $formData,
            FormIdentity::verifiedConsent($postedIdentity, (int) $this->context->shop->id),
            (string) $this->context->language->iso_code
        );
        if ($consentResult['refused']) {
            $this->context->smarty->assign('everblock_errors', [$this->translate('Please accept the consent to send this form.')]);
            $response = $this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/error.tpl');
            return $this->terminateWithResponse($response);
        }
        $consent = $consentResult['consent'];
        // Cases de consentement psgdpr : ni dans l'e-mail ni dans les valeurs conservees.
        $formData = ConsentCapture::withoutPsgdprFields($formData);

        // Contenu du message HTML : libelles verifies des champs a cle, nom poste sinon.
        $messageContent = MailBodyBuilder::build(
            $formData,
            FormIdentity::verifiedForm($postedIdentity, (int) $this->context->shop->id)['labels']
        );

        // Si le contenu est vide, pas de message a envoyer.
        if (trim(strip_tags($messageContent)) === '') {
            return $this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/error.tpl');
        }

        // Consentement donne (libelle signe affiche, ou case psgdpr).
        if ($consent !== null) {
            $consentText = $consent['source'] === 'psgdpr' ? $this->translate('psgdpr consent') : $consent['label'];
            $messageContent .= '<p><strong>' . $this->translate('Consent:') . '</strong> ' . htmlspecialchars((string) $consentText) . '</p>';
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

        // Tous les controles sont passes : l'envoi compte pour la limite par IP.
        $this->registerSpamHit();

        // Conservation de l'envoi (si activee) : apres tous les controles, avant l'e-mail. Ne bloque jamais l'envoi.
        $submissionId = $this->recordSubmission($formData, $attachments, $consent);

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
            $this->markSubmissionMailSent($submissionId, (bool) $allSent);
        } catch (Exception $e) {
            PrestaShopLogger::addLog($e->getMessage());
            $template = 'error.tpl';
        }

        return $this->terminateWithResponse($this->context->smarty->fetch(_PS_MODULE_DIR_ . '/everblock/views/templates/front/' . $template));
    }

    /**
     * Verdict of the built-in anti-spam. Never throws: on any failure the submission goes on.
     *
     * @param array<string, mixed> $formData
     */
    protected function spamVerdict(array $formData): string
    {
        try {
            return $this->spamGuard()->check($formData, (string) Tools::getRemoteAddr());
        } catch (\Throwable $exception) {
            PrestaShopLogger::addLog('Everblock contact: anti-spam skipped: ' . $exception->getMessage(), 3);

            return SpamGuard::RESULT_OK;
        }
    }

    /**
     * Counts the accepted submission for the per-IP limit. Never throws.
     */
    protected function registerSpamHit(): void
    {
        try {
            $this->spamGuard()->registerHit((string) Tools::getRemoteAddr());
        } catch (\Throwable $exception) {
            PrestaShopLogger::addLog('Everblock contact: rate limit hit not counted: ' . $exception->getMessage(), 3);
        }
    }

    protected function spamGuard(): SpamGuard
    {
        return new SpamGuard(RepositoryProvider::connection(), RepositoryProvider::databasePrefix());
    }

    /**
     * @param array<string, mixed> $formData
     * @param array<int, array<string, mixed>> $attachments
     * @param array<string, mixed>|null $consent
     */
    protected function recordSubmission(array $formData, array $attachments, ?array $consent = null): ?int
    {
        try {
            if ((int) Configuration::get(SubmissionRecorder::SETTING_STORE) !== 1) {
                return null;
            }
            $shopId = (int) $this->context->shop->id;
            $posted = isset($formData['everform']) && is_string($formData['everform']) ? $formData['everform'] : null;
            $form = FormIdentity::verifiedForm($posted, $shopId);
            $fields = SubmissionRecorder::buildFields(
                $formData,
                $form['labels'],
                array_map(static function (array $attachment): string {
                    return (string) $attachment['name'];
                }, $attachments)
            );
            $shopHosts = array_filter([
                (string) ($this->context->shop->domain ?? ''),
                (string) ($this->context->shop->domain_ssl ?? ''),
            ]);
            $pageUrl = SubmissionRecorder::pageUrlFromReferer((string) ($_SERVER['HTTP_REFERER'] ?? ''), $shopHosts);

            return $this->submissionRecorder()->record(
                $form['name'],
                $shopId,
                (int) $this->context->language->id,
                $pageUrl,
                $fields,
                $consent
            );
        } catch (\Throwable $exception) {
            PrestaShopLogger::addLog('Everblock contact: submission not stored: ' . $exception->getMessage(), 3);

            return null;
        }
    }

    protected function markSubmissionMailSent(?int $submissionId, bool $sent): void
    {
        if ($submissionId === null) {
            return;
        }
        try {
            $this->submissionRecorder()->markMailSent($submissionId, $sent);
        } catch (\Throwable $exception) {
            PrestaShopLogger::addLog('Everblock contact: mail_sent not updated: ' . $exception->getMessage(), 3);
        }
    }

    protected function submissionRecorder(): SubmissionRecorder
    {
        return new SubmissionRecorder(
            new SubmissionRepository(RepositoryProvider::connection(), RepositoryProvider::databasePrefix())
        );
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
