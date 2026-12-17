<?php

declare(strict_types=1);

namespace Everblock\Tools\Controller\Admin;

use Configuration;
use Everblock\Tools\ContactForm\SubmissionCsvExporter;
use Everblock\Tools\ContactForm\SubmissionListQuery;
use Everblock\Tools\ContactForm\SubmissionRecorder;
use Everblock\Tools\ContactForm\SubmissionRepository;
use Everblock\Tools\Service\EverblockTools;
use Language;
use PrestaShopBundle\Controller\Admin\FrameworkBundleAdminController;
use PrestaShopBundle\Security\Attribute\AdminSecurity;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Contracts\Translation\TranslatorInterface;
use Validate;

/**
 * Ecrans du back-office des envois de formulaires : liste des formulaires, envois, detail, export CSV, suppressions.
 */
final class EverblockFormController extends FrameworkBundleAdminController
{
    private const PER_PAGE = 50;
    private const MAX_BULK_IDS = 5000;
    private const PREVIEW_FIELDS = 3;
    private const PREVIEW_LENGTH = 80;

    public function __construct(
        private SubmissionRepository $submissions,
        private SubmissionCsvExporter $exporter,
        private TranslatorInterface $translator
    ) {
    }

    /**
     * @\PrestaShopBundle\Security\Annotation\AdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function formsAction(): Response
    {
        $ready = $this->ensureStorage();
        if ($ready) {
            // Expired submissions and finished anti-spam windows are purged on opening, in addition to
            // the purgeFormSubmissions cron action.
            try {
                EverblockTools::purgeFormSubmissions();
            } catch (\Throwable $exception) {
                $this->addFlash('error', $this->transAdmin('The expired submissions could not be purged.'));
            }
        }

        return $this->render('@Modules/everblock/templates/admin/forms.html.twig', $this->screenContext(
            'Ever Block - ' . $this->transAdmin('Forms'),
            [
                'forms' => $ready ? $this->submissions->listForms($this->shopId()) : [],
                'store_enabled' => (bool) Configuration::get(SubmissionRecorder::SETTING_STORE),
                'retention_days' => (int) Configuration::get('EVERBLOCK_FORM_RETENTION_DAYS'),
            ]
        ));
    }

    /**
     * @\PrestaShopBundle\Security\Annotation\AdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function submissionsAction(Request $request, string $formName): Response
    {
        $this->ensureStorage();
        $query = SubmissionListQuery::fromArray($request->query->all());
        $shopId = $this->shopId();
        $total = $this->submissions->countByForm($shopId, $formName, $query->from, $query->to);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($query->page, $pages);

        return $this->render('@Modules/everblock/templates/admin/form_submissions.html.twig', $this->screenContext(
            'Ever Block - ' . $this->transAdmin('Forms'),
            [
                'form_name' => $formName,
                'submissions' => $this->withPreview($this->submissions->listByForm($shopId, $formName, $query->from, $query->to, $page, self::PER_PAGE)),
                'from' => $query->from,
                'to' => $query->to,
                'page' => $page,
                'pages' => $pages,
                'total' => $total,
                'period' => $query->toParameters(false),
            ]
        ));
    }

    /**
     * @\PrestaShopBundle\Security\Annotation\AdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function submissionAction(string $formName, int $id): Response
    {
        $this->ensureStorage();
        $submission = $this->submissions->find($id, $this->shopId());
        if ($submission === null || (string) $submission['form_name'] !== $formName) {
            throw $this->createNotFoundException('Unknown form submission.');
        }

        return $this->render('@Modules/everblock/templates/admin/form_submission.html.twig', $this->screenContext(
            'Ever Block - ' . $this->transAdmin('Forms'),
            [
                'form_name' => $formName,
                'submission' => $submission,
                'lang' => $this->isoCode((int) $submission['id_lang']),
            ]
        ));
    }

    /**
     * @\PrestaShopBundle\Security\Annotation\AdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function exportAction(Request $request, string $formName): Response
    {
        $this->ensureStorage();
        $query = SubmissionListQuery::fromArray($request->request->all());
        $rows = $this->submissions->listAllByForm($this->shopId(), $formName, $query->from, $query->to);
        $langs = [];
        foreach ($rows as &$row) {
            $langId = (int) $row['id_lang'];
            $langs[$langId] = $langs[$langId] ?? $this->isoCode($langId);
            $row['lang'] = $langs[$langId];
        }
        unset($row);

        $response = new Response($this->exporter->export($rows));
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            'everblock-' . $formName . '-' . date('Ymd-His') . '.csv'
        ));
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @\PrestaShopBundle\Security\Annotation\AdminSecurity("is_granted('delete', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('delete', request.get('_legacy_controller'))")]
    public function deleteSubmissionsAction(Request $request, string $formName): RedirectResponse
    {
        $this->ensureStorage();
        // all() without argument: the keyed form only exists since Symfony 5.1 (PrestaShop 8 runs 4.4).
        $input = $request->request->all();
        $query = SubmissionListQuery::fromArray($input);
        $shopId = $this->shopId();

        if (($input['all'] ?? null) === '1') {
            $deleted = $this->submissions->deleteForm($shopId, $formName);
        } else {
            $ids = is_array($input['ids'] ?? null) ? $input['ids'] : [];
            $ids = array_slice(array_values(array_filter(
                array_map('intval', array_filter($ids, 'is_scalar')),
                static fn (int $id): bool => $id > 0
            )), 0, self::MAX_BULK_IDS);
            if ($ids === []) {
                $this->addFlash('error', $this->transAdmin('No submission selected.'));

                return $this->redirectToRoute('admin_everblock_form_submissions', ['formName' => $formName] + $query->toParameters());
            }
            $deleted = $this->submissions->deleteIds($shopId, $ids);
        }
        $this->addFlash('success', $this->transAdmin('%count% submission(s) deleted.', ['%count%' => $deleted]));

        return $this->redirectToRoute('admin_everblock_form_submissions', ['formName' => $formName] + $query->toParameters(false));
    }

    /**
     * @\PrestaShopBundle\Security\Annotation\AdminSecurity("is_granted('delete', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('delete', request.get('_legacy_controller'))")]
    public function deleteByEmailAction(Request $request): RedirectResponse
    {
        $this->ensureStorage();
        $input = $request->request->all();
        $email = $input['email'] ?? null;
        $email = is_string($email) ? trim($email) : '';
        if ($email === '' || !Validate::isEmail($email)) {
            $this->addFlash('error', $this->transAdmin('Please enter a valid email address.'));

            return $this->redirectToRoute('admin_everblock_forms');
        }

        $deleted = $this->submissions->deleteByEmail($email);
        $this->addFlash('success', $this->transAdmin('%count% submission(s) deleted.', ['%count%' => $deleted]));

        return $this->redirectToRoute('admin_everblock_forms');
    }

    /**
     * Creates the form tables and settings when the 9.2.0 upgrade has not run yet (idempotent), so no
     * screen fails with a missing table. On failure (already logged) the screen shows an error.
     */
    private function ensureStorage(): bool
    {
        if (EverblockTools::ensureFormStorage()) {
            return true;
        }
        $this->addFlash('error', $this->transAdmin('The form tables could not be created, see the PrestaShop logs.'));

        return false;
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return array<string, mixed>
     */
    private function screenContext(string $title, array $parameters): array
    {
        return $parameters + [
            'layoutTitle' => $title,
            'section' => 'forms',
            'config' => ['route' => 'admin_everblock_forms'],
            'sections' => EverblockAdminController::SECTION_CONFIG,
        ];
    }

    /**
     * Adds the language code and a preview (first three "label: value" pairs, values truncated) to list rows.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function withPreview(array $rows): array
    {
        $langs = [];
        foreach ($rows as &$row) {
            $langId = (int) $row['id_lang'];
            $langs[$langId] = $langs[$langId] ?? $this->isoCode($langId);
            $row['lang'] = $langs[$langId];
            $preview = [];
            foreach (array_slice((array) $row['fields'], 0, self::PREVIEW_FIELDS) as $field) {
                $value = $field['value'] ?? '';
                $value = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
                $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
                if (mb_strlen($value, 'UTF-8') > self::PREVIEW_LENGTH) {
                    $value = mb_substr($value, 0, self::PREVIEW_LENGTH, 'UTF-8') . '...';
                }
                $preview[] = ['label' => (string) ($field['label'] ?? $field['key'] ?? ''), 'value' => $value];
            }
            $row['preview'] = $preview;
        }
        unset($row);

        return $rows;
    }

    private function isoCode(int $langId): string
    {
        $iso = Language::getIsoById($langId);

        return is_string($iso) && $iso !== '' ? $iso : (string) $langId;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function transAdmin(string $message, array $parameters = []): string
    {
        return $this->translator->trans($message, $parameters, 'Modules.Everblock.Admin');
    }

    private function shopId(): int
    {
        return (int) \Context::getContext()->shop->id;
    }
}
