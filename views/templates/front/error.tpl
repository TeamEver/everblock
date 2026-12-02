{*
 * 2019-2025 Team Ever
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
 *  @copyright 2019-2025 Team Ever
 *  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*}

<div class="modal fade evercontactModal" id="evercontactModal" tabindex="-1"  role="dialog" aria-labelledby="evercontactModal" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content text-center">
            <div class="modal-body text-center">
                <div class="alert alert-warning">
                    {if isset($everblock_errors) && $everblock_errors}
                        {foreach $everblock_errors as $everblock_error}<p>{$everblock_error|escape:'htmlall':'UTF-8'}</p>{/foreach}
                    {else}
                        <p>{l s='An error has occurred, please try later' d='Modules.Everblock.Front'}</p>
                    {/if}
                </div>
            </div>
        </div>
    </div>
</div>
