<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once __DIR__ . '/../includes/db_config.php';
require_once __DIR__ . '/../includes/has_premium_access.php';
$isLoggedIn = isset($_SESSION['user_id']) || !empty($_SESSION['calcforadvisors_subscriber_id']);
$isPremium = has_premium_access();
// Don't close PHP yet - keep variables in scope
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include("../includes/analytics.php"); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Model Roth conversions from traditional IRA. See tax cost, RMD impact, break-even age, and lifetime tax savings.">
    <title>Roth Conversion Calculator</title>
    <?php $og_title = $ld_name = 'Roth Conversion Calculator'; $og_description = $ld_description = 'Model Roth conversions from traditional IRA. See tax cost, RMD impact, break-even age, and lifetime tax savings.'; include(__DIR__ . '/../includes/og-twitter-meta.php'); include(__DIR__ . '/../includes/json-ld-softwareapp.php'); ?>
    <link rel="stylesheet" href="../css/styles.css">
</head>
<body>

    <!-- Premium Banner -->
    <?php include('../includes/premium-banner-include.php'); ?>

    <div class="wrap">
        <?php include(__DIR__ . '/../includes/back-link-include.php'); ?>

        <header>
            <h1>Roth Conversion Calculator</h1>
            <p class="sub">Analyze the benefits of converting traditional IRA funds to Roth, considering current vs future tax brackets, RMDs, and Medicare IRMAA thresholds</p>
            <p style="margin:10px 0 0;"><a href="simplify/">Simple version</a></p>
        </header>

        <div class="info-box-blue" style="margin-bottom: 30px;">
            <h2>How this tool works</h2>
            <p style="margin-bottom: 0;">Enter your account balances, income, tax assumptions, and conversion amount. The calculator compares the tax you pay today with modeled future taxes, RMDs, and Medicare IRMAA effects. Use the result to compare a few possible conversion paths—not as a tax filing or personal recommendation.</p>
        </div>

        <div class="info-box-blue" style="margin-bottom: 30px;">
            <h2>Understanding Roth Conversions</h2>
            <p>Converting traditional IRA funds to a Roth IRA means paying taxes now on the converted amount, but all future growth and withdrawals will be tax-free. This calculator helps you analyze whether converting makes sense by comparing the tax cost today versus the tax savings in retirement, while considering Required Minimum Distributions (RMDs), Medicare IRMAA surcharges (2-year lookback), the 3.8% Net Investment Income Tax (NIIT), and the opportunity cost of paying taxes early (discount rate).</p>
        </div>

        <div class="info-box-blue" style="margin-bottom: 30px;">
            <h2>Sequence of returns risk</h2>
            <p style="margin-bottom: 0;">The growth rate you enter is applied every year. Real investment returns do not arrive in a smooth line. A stretch of poor returns early on, while money is being withdrawn, can leave a much smaller balance than this result, even when the average return over the whole period matches the rate you entered.</p>
        </div>

<?php if ($isPremium): ?>
<div class="premium-features" style="background: #f0fff4; border: 2px solid #48bb78; border-radius: 8px; padding: 20px; margin-bottom: 30px;">
    <h3 style="margin-top: 0; color: #22543d;">💾 Premium Features</h3>
    <div style="display: flex; gap: 15px; flex-wrap: wrap; align-items: center;">
        <button type="button" id="saveScenarioBtn" class="btn-primary" style="background: #48bb78;" title="Store your current inputs and results for later">Save Scenario</button>
        <button type="button" id="loadScenarioBtn" class="btn-secondary" title="Open a previously saved scenario">Load Scenario</button>
        <button type="button" id="compareScenariosBtn" class="btn-primary" style="background: #f59e0b; color: white;" title="Side-by-side comparison of two saved scenarios">⚖️ Compare Scenarios</button>
        <button type="button" id="downloadPdfBtn" class="btn-primary" style="background: #e53e3e; color: white;" title="Full report with chart and year-by-year table (PDF)">📄 Download PDF</button>
        <button type="button" id="downloadCsvBtn" class="btn-primary" style="background: #3182ce; color: white;" title="Year-by-year data for Excel or spreadsheets">📊 Export CSV</button>
        <span id="saveStatus" style="color: #22543d; font-weight: 600;"></span>
    </div>
    <p style="margin: 12px 0 0 0; font-size: 13px; color: #4a5568; line-height: 1.5;">
        <strong>Save</strong> / <strong>Load</strong> — Store and recall scenarios in a local encrypted vault on this browser. <strong>Compare</strong> — See two scenarios side-by-side. <strong>PDF</strong> — Full report with chart. <strong>CSV</strong> — Spreadsheet data. Personalized AI explanations are unavailable.
    </p>
    <div id="rbVaultPanel" style="margin-top: 16px; padding-top: 12px; border-top: 1px solid #bbf7d0;">
        <p id="rbVaultStatus" style="margin: 0 0 10px; color: #22543d;"></p>
        <div data-vault-create hidden>
            <button type="button" class="btn-secondary" data-action="create">Create vault</button>
        </div>
        <div data-vault-unlock hidden>
            <button type="button" class="btn-secondary" data-action="unlock">Unlock vault</button>
            <button type="button" class="btn-secondary" data-action="recover">Use recovery key</button>
        </div>
        <div data-vault-unlocked hidden>
            <button type="button" class="btn-secondary" data-action="lock">Lock vault</button>
            <button type="button" class="btn-secondary" data-action="export">Export encrypted backup</button>
        </div>
        <div data-vault-restore>
            <label style="margin-right: 8px;">Restore backup with passphrase <input type="file" accept="application/json" data-action="import-passphrase"></label>
            <label>Restore backup with recovery key <input type="file" accept="application/json" data-action="import-recovery"></label>
        </div>
        <div data-vault-locked>
            <p style="margin: 8px 0 0; font-size: 13px; color: #4a5568;">Unlocking is separate from your login password. A password reset does not unlock saved Roth scenarios. Restore is available before a vault exists and while the vault is locked.</p>
        </div>
        <p style="margin: 10px 0 0; font-size: 13px; color: #4a5568;">Roth PDF and CSV exports, prefilled calculator URLs, and older readable Roth records on the server remain outside this vault. This is not site-wide financial privacy.</p>
    </div>
</div>
<?php endif; ?>

        <form id="rothForm">
            <h3>Personal Information</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="currentAge" style="display: block; margin-bottom: 5px; font-weight: 600;">Current Age</label>
                    <input type="number" id="currentAge" value="60" min="18" max="100" required style="width: 100%;">
                </div>
                <div>
                    <label for="retirementAge" style="display: block; margin-bottom: 5px; font-weight: 600;">Retirement Age</label>
                    <input type="number" id="retirementAge" value="" placeholder="Blank if already retired" style="width: 100%;">
                    <small style="color: #666;">Leave blank if you are already retired. If you are still working, enter the age when paychecks stop.</small>
                </div>
                <div>
                    <label for="lifeExpectancy" style="display: block; margin-bottom: 5px; font-weight: 600;">Your Life Expectancy</label>
                    <input type="number" id="lifeExpectancy" value="90" min="60" max="120" required style="width: 100%;">
                    <small style="color: #666;">If “One Spouse Dies First” below is unchecked and Your Death Age is 0, the plan stops at this age. If you use that section, the plan can continue until your spouse’s life expectancy.</small>
                </div>
                <div>
                    <label for="filingStatus" style="display: block; margin-bottom: 5px; font-weight: 600;">Filing Status</label>
                    <select id="filingStatus" required style="width: 100%;">
                        <option value="single">Single</option>
                        <option value="married" selected>Married Filing Jointly</option>
                        <option value="married_separate">Married Filing Separately</option>
                        <option value="head">Head of Household</option>
                    </select>
                </div>
                <div id="spouseAgeWrap" style="display: none;">
                    <label for="spouseAge" style="display: block; margin-bottom: 5px; font-weight: 600;">Spouse Age</label>
                    <input type="number" id="spouseAge" value="" min="18" max="120" style="width: 100%;">
                    <small style="color: #666;">Used to compute the extra 65+ standard deduction for joint returns.</small>
                </div>
            </div>

            <h3 style="margin-top: 30px;">Financial Situation</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="traditionalIRA" style="display: block; margin-bottom: 5px; font-weight: 600;">Traditional IRA/401(k) Balance ($)</label>
                    <input type="number" id="traditionalIRA" value="500000" min="0" step="any" required style="width: 100%;">
                    <small style="color: #666;">Current balance in traditional retirement accounts</small>
                </div>
                <div>
                    <label for="rothIRA" style="display: block; margin-bottom: 5px; font-weight: 600;">Current Roth IRA Balance ($)</label>
                    <input type="number" id="rothIRA" value="50000" min="0" step="any" required style="width: 100%;">
                    <small style="color: #666;">Current balance in Roth accounts</small>
                </div>
                <input type="hidden" id="currentIncome" value="0">
                <div>
                    <label for="otherOrdinaryIncome" style="display: block; margin-bottom: 5px; font-weight: 600;">Pension or Other Taxable Income ($)</label>
                    <input type="number" id="otherOrdinaryIncome" value="0" min="0" step="any" style="width: 100%;">
                    <small id="otherOrdinaryIncomeHelp" style="color: #666;">Pension or similar income that is taxed like wages. Do not include Social Security, IRA withdrawals, or Roth conversions.</small>
                </div>
            </div>

            <p id="workIncomeRetiredNote" style="display:none; margin: -8px 0 25px; padding: 12px 14px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; color:#334155; font-size:14px; line-height:1.45;">
                Wages and 401(k) contributions are skipped because you are already retired. Enter a retirement age above your current age only if you are still working and want those included.
            </p>
            <div id="workIncomeWrap" style="display:grid; grid-template-columns:repeat(auto-fit,minmax(250px,1fr)); gap:15px; margin-bottom:25px;">
                <div>
                    <label for="earnedIncome" style="display:block; margin-bottom:5px; font-weight:600;">Current Wages ($)</label>
                    <input type="number" id="earnedIncome" value="0" min="0" max="100000000" style="width:100%;">
                    <small style="color:#666;">Pay from a job, before retirement. This income stops at the retirement age above.</small>
                </div>
                <div>
                    <label for="annualPreTaxContribution" style="display:block; margin-bottom:5px; font-weight:600;">Annual Traditional 401(k)/IRA Contribution ($)</label>
                    <input type="number" id="annualPreTaxContribution" value="0" min="0" max="100000000" style="width:100%;">
                    <small style="color:#666;">Money from those wages that goes into a traditional 401(k) or IRA each year, while you are still working. It cannot be more than your wages.</small>
                </div>
            </div>
            <h3 style="margin-top: 30px;">Social Security and Taxable Brokerage</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div><label for="socialSecuritySelf" style="display:block;margin-bottom:5px;font-weight:600;">Your Annual Social Security ($)</label><input type="number" id="socialSecuritySelf" value="0" min="0" step="any" style="width:100%;"><small style="color:#666;">Enter the Social Security amount before Medicare is withheld. Do not enter the smaller deposit after Medicare Part B or Part D is taken out. The calculator taxes this full amount and does not subtract the standard Medicare premium. Any extra IRMAA charge is added separately in the Medicare section below. Choosing a later claiming age below does not increase this dollar amount. Enter the benefit you will actually receive at that claiming age.</small></div>
                <div><label for="socialSecuritySpouse" style="display:block;margin-bottom:5px;font-weight:600;">Spouse Annual Social Security ($)</label><input type="number" id="socialSecuritySpouse" value="0" min="0" step="any" style="width:100%;"><small style="color:#666;">Enter the Social Security amount before Medicare is withheld. Choosing a later claiming age below does not increase this dollar amount. After a modeled death, the survivor keeps the higher of the two benefits, not both.</small></div>
                <div><label for="taxableAccount" style="display:block;margin-bottom:5px;font-weight:600;">Taxable Brokerage Balance ($)</label><input type="number" id="taxableAccount" value="0" min="0" step="any" style="width:100%;"><small style="color:#666;">Today’s value of investments outside an IRA or Roth, such as a regular brokerage account. Do not put your traditional IRA or Roth IRA here.</small></div>
                <div><label for="taxableCostBasis" style="display:block;margin-bottom:5px;font-weight:600;">What You Paid for That Brokerage Account ($)</label><input type="number" id="taxableCostBasis" value="0" min="0" step="any" style="width:100%;"><small style="color:#666;">This is the cost basis: what you paid, not today’s value. If the calculator later sells some of this account to pay taxes or spending, the taxable gain is the sale amount minus a share of what you paid. If you paid about what it is worth now, the gain is small. Enter 0 only if you paid nothing.</small></div>
                <div><label for="annualOrdinaryInvestmentIncome" style="display:block;margin-bottom:5px;font-weight:600;">Yearly Interest and Ordinary Dividends ($)</label><input type="number" id="annualOrdinaryInvestmentIncome" value="0" min="0" step="any" style="width:100%;"><small style="color:#666;">Cash you receive each year that is taxed like wages: bank interest and ordinary dividends. This is not the account’s price going up, and it is not a sale of the account.</small></div>
                <div><label for="annualLongTermGains" style="display:block;margin-bottom:5px;font-weight:600;">Yearly Qualified Dividends and Long-Term Gains ($)</label><input type="number" id="annualLongTermGains" value="0" min="0" step="any" style="width:100%;"><small style="color:#666;">Cash taxed at the lower capital-gains rate: qualified dividends, and long-term gains you expect to realize each year. Do not put ordinary interest here. Do not include this cash again in the account’s growth rate.</small></div>
            </div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:15px;"><div><label for="socialSecurityClaimingAge" style="display:block;font-weight:600;">Social Security Claiming Age</label><input type="number" id="socialSecurityClaimingAge" value="62" min="62" max="70" style="width:100%;"><small style="color:#666;">This only decides when the dollar amount above starts. It does not raise or lower that amount.</small></div><div><label for="spouseClaimingAge" style="display:block;font-weight:600;">Spouse Claiming Age</label><input type="number" id="spouseClaimingAge" value="62" min="62" max="70" style="width:100%;"><small style="color:#666;">This only decides when the spouse’s dollar amount above starts. It does not raise or lower that amount.</small></div></div>
            <h3 style="margin-top: 18px;">Spending from your portfolio (optional)</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="annualPortfolioWithdrawalRate" style="display: block; margin-bottom: 5px; font-weight: 600;">Annual Portfolio Withdrawal (%)</label>
                    <input type="number" id="annualPortfolioWithdrawalRate" value="0" min="0" max="20" step="any" style="width: 100%;">
                    <small style="color: #666;">Percent of your total portfolio (Traditional + Roth) you plan to withdraw each year for spending. Traditional withdrawals are taxable; Roth is tax‑free. RMDs still happen separately.</small>
                </div>
                <div>
                    <label for="withdrawalMode" style="display: block; margin-bottom: 5px; font-weight: 600;">Withdrawal Mode</label>
                    <select id="withdrawalMode" style="width: 100%;">
                        <option value="target_after_tax" selected>Solve withdrawals for target after-tax spending</option>
                        <option value="rate">Legacy fixed withdrawal %</option>
                    </select>
                    <small style="color: #666;">If you choose “target after‑tax,” the calculator will increase withdrawals as needed to cover conversion/RMD taxes while maintaining your spending target.</small>
                </div>
                <div id="targetSpendingWrap" style="display: none;">
                    <label for="targetAfterTaxSpending" style="display: block; margin-bottom: 5px; font-weight: 600;">Target Annual Spending (after tax) ($)</label>
                    <input type="number" id="targetAfterTaxSpending" value="110000" min="0" step="any" style="width: 100%;">
                    <small style="color: #666;">Target annual spending after federal income taxes. The model will solve for the portfolio withdrawals needed to hit this target.</small>
                </div>
                <div>
                    <label for="withdrawalOrder" style="display: block; margin-bottom: 5px; font-weight: 600;">Withdrawal Order</label>
                    <select id="withdrawalOrder" style="width: 100%;">
                        <option value="traditional_to_bracket_then_roth" selected>Traditional to target bracket, then Roth</option>
                        <option value="traditional_then_roth">Traditional first, then Roth</option>
                        <option value="roth_then_traditional">Roth first, then Traditional</option>
                    </select>
                    <small style="color: #666;">Traditional withdrawals are taxed as income; Roth withdrawals are tax‑free.</small>
                </div>
                <div><label for="targetMarginalRate" style="display:block;margin-bottom:5px;font-weight:600;">Target Ordinary Tax Bracket (%)</label><select id="targetMarginalRate" style="width:100%;"><option value="12" selected>12%</option><option value="22">22%</option><option value="24">24%</option><option value="32">32%</option></select><small style="color:#666;">For bracket filling and the bracket-aware withdrawal order. Spending withdrawals and brokerage gains may push final income above this target.</small></div>
                <div><label for="taxPaymentSource" style="display:block;margin-bottom:5px;font-weight:600;">Pay Conversion Tax From</label><select id="taxPaymentSource" style="width:100%;"><option value="taxable" selected>Outside Taxable Cash/Brokerage</option><option value="roth">Roth IRA</option><option value="traditional">Withhold From IRA (net conversion)</option></select></div>
            </div>

            <h3 style="margin-top: 30px;">Optional: One Spouse Dies First</h3>
            <label><input type="checkbox" id="modelLongevity"> Keep the plan going until the second spouse dies</label>
            <p>Leave this unchecked, and leave Your Death Age at 0, to use only Your Life Expectancy at the top. Check this box to continue until whichever spouse lives longer. Your Life Expectancy at the top is still your lifespan. Spouse Life Expectancy is your spouse’s. After the first death, the tax return changes from joint to single the next year.</p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:15px;margin-bottom:25px;">
                <div><label for="deathAge" style="display:block;margin-bottom:5px;font-weight:600;">Your Death Age, if sooner (0 = use the age at the top)</label><input type="number" id="deathAge" value="0" min="0" max="120" style="width:100%;"><small style="color:#666;">Leave at 0 in almost every case. Enter an age only to test dying before Your Life Expectancy. That year is still a joint return. The survivor files single the following year, and the plan can continue to the spouse’s life expectancy.</small></div>
                <div><label for="survivorLifeExpectancy" style="display:block;margin-bottom:5px;font-weight:600;">Spouse Life Expectancy</label><input type="number" id="survivorLifeExpectancy" value="95" min="60" max="120" style="width:100%;"><small style="color:#666;">Used only if the box above is checked, or if Your Death Age is filled in. This is not a second copy of Your Life Expectancy.</small></div>
                <div><label for="survivorSpendingPercent" style="display:block;margin-bottom:5px;font-weight:600;">Survivor Spending (% of Joint)</label><input type="number" id="survivorSpendingPercent" value="75" min="0" max="100" step="any" style="width:100%;"></div>
                <div><label for="survivorIncomePercent" style="display:block;margin-bottom:5px;font-weight:600;">Other Income Continuing to Survivor (%)</label><input type="number" id="survivorIncomePercent" value="100" min="0" max="100" step="any" style="width:100%;"></div>
            </div>

            <h3 style="margin-top: 30px;">Conversion Strategy</h3>
            <button type="button" id="presetWorking">Convert While Working (Fill 24%)</button>
            <button type="button" id="presetRetired">Wait Until Retirement (Fill 22%)</button>
            <p>Presets use your inputs and the selected end age (default age 74). Outside funding uses brokerage first, then IRA/Roth if depleted. IRA withholding reduces the gross conversion reaching Roth. Withholding before age 59½ may incur a penalty; early-distribution penalties are not modeled.</p>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="conversionAmount" style="display: block; margin-bottom: 5px; font-weight: 600;">Annual Conversion Amount ($)</label>
                    <input type="number" id="conversionAmount" value="50000" min="0" step="any" required style="width: 100%;">
                    <small style="color: #666;">Amount to convert each year</small>
                </div>
<div><label for="conversionStartAge" style="display:block;font-weight:600;">Conversion Start Age</label><input type="number" id="conversionStartAge" value="" min="18" max="120" style="width:100%;"><small>Blank starts at current age.</small></div><div><label for="conversionEndAge" style="display:block;font-weight:600;">Conversion End Age</label><input type="number" id="conversionEndAge" value="" min="18" max="120" style="width:100%;"><small>Inclusive. Blank uses the legacy conversion duration.</small></div><div><label for="conversionYears" style="display:block;font-weight:600;">Legacy Conversion Duration (years)</label><input type="number" id="conversionYears" value="5" min="1" max="100" style="width:100%;"><small>Used when end age is blank.</small></div><div><label for="conversionStrategy">Conversion Strategy</label><select id="conversionStrategy"><option value="fixed">Fixed Annual Dollar Amount</option><option value="bracket">Fill Up To Target Bracket</option></select></div>
            </div>

            <h3 style="margin-top: 30px;">Medicare IRMAA</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer;">
                        <input type="checkbox" id="includeIrmaa" checked>
                        Include Medicare IRMAA surcharges
                    </label>
                    <small style="color: #666; display: block; margin-top: 6px;">Adds Part B &amp; Part D income-related premium surcharges to all-in tax cost. Uses a 2-year income lookback (same as Social Security / Medicare).</small>
                </div>
                <div>
                    <label for="medicareStartAge" style="display: block; margin-bottom: 5px; font-weight: 600;">Medicare Enrollment Age</label>
                    <input type="number" id="medicareStartAge" value="65" min="62" max="70" required style="width: 100%;">
                    <small style="color: #666;">Age when you (and spouse, if married) enroll in Medicare Part B. IRMAA applies once enrolled.</small>
                </div>
                <div>
                    <label for="taxExemptInterest" style="display: block; margin-bottom: 5px; font-weight: 600;">Annual Tax-Exempt Interest ($)</label>
                    <input type="number" id="taxExemptInterest" value="0" min="0" step="any" style="width: 100%;">
                    <small style="color: #666;">Municipal bond interest (Form 1040 line 2a). Added to gross income for MAGI / IRMAA thresholds.</small>
                </div>
            </div>

            <h3 style="margin-top: 30px;">Net Investment Income Tax (NIIT)</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label style="display: flex; align-items: center; gap: 8px; font-weight: 600; cursor: pointer;">
                        <input type="checkbox" id="includeNiit" checked>
                        Include NIIT (3.8% surtax)
                    </label>
                    <small style="color: #666; display: block; margin-top: 6px;">Applies when MAGI exceeds $200k (single/HOH), $250k (MFJ), or $125k (MFS). Tax is 3.8% on the lesser of net investment income or MAGI above the threshold.</small>
                </div>
                <div><small style="color:#666;">NIIT uses the taxable interest, dividends, capital gains, and gains recognized on brokerage sales entered above.</small></div>
            </div>

            <h3 style="margin-top: 30px;">Assumptions</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="returnRate" style="display: block; margin-bottom: 5px; font-weight: 600;">Expected Annual Investment Return (%)</label>
                    <input type="number" id="returnRate" value="7" min="0" max="20" step="any" required style="width: 100%;">
                    <small style="color: #666;">Expected portfolio growth rate</small>
                </div>
                <div><label for="taxableReturnRate" style="display:block;margin-bottom:5px;font-weight:600;">Taxable Brokerage Return (%)</label><input type="number" id="taxableReturnRate" value="5" min="0" max="20" step="any" style="width:100%;"></div>
                <div>
                    <label for="inflationRate" style="display: block; margin-bottom: 5px; font-weight: 600;">Expected Annual Inflation Rate (%)</label>
                    <input type="number" id="inflationRate" value="2.5" min="0" max="10" step="any" required style="width: 100%;">
                    <small style="color: #666;">For adjusting brackets over time</small>
                </div>
                <div>
                    <label for="discountRate" style="display: block; margin-bottom: 5px; font-weight: 600;">Tax Discount Rate (%) — Optional</label>
                    <input type="number" id="discountRate" value="0" min="0" max="15" step="any" style="width: 100%;">
                    <small style="color: #666;">Opportunity cost of paying taxes now vs. later. Tax dollars paid today could stay invested (e.g., in an index fund). A higher rate makes future tax savings worth less in today&rsquo;s dollars. Try 3&ndash;7% to match expected portfolio returns. Leave at 0 for nominal (undiscounted) totals only.</small>
                </div>
            </div>

            <div style="text-align: center; margin: 30px 0;">
                <button type="submit" class="button" style="font-size: 1.1em; padding: 12px 30px;">Calculate</button>
            </div>
        </form>

        <div id="results" class="results-container" style="display: none;">
            <h2>Conversion Analysis</h2>
            <div id="resultsContent"></div>
            <?php if ($isPremium): ?>
            <div class="explain-results-block" style="margin: 24px 0; padding: 24px; background: #f0fdf4; border: 2px solid #0d9488; border-radius: 12px;">
                <button type="button" id="explainResultsBtnInResults" class="btn-primary" hidden style="background: #0d9488; color: white; font-size: 16px; padding: 14px 28px; font-weight: 700;">🤖 Explain my results</button>
                <p style="margin: 12px 0 0 0; font-size: 15px; color: #166534; line-height: 1.5;">Plain-language takeaways on this page are generated in your browser. Personalized AI explanations are unavailable.</p>
            </div>
            <?php endif; ?>
            <?php $share_title = 'Roth Conversion Calculator'; $share_text = 'Check out the Roth Conversion calculator at ronbelisle.com — analyze when and how much to convert.'; include(__DIR__ . '/../includes/share-results-block.php'); ?>
        </div>

        <?php if (!$isPremium): ?>
        <?php
        $premium_upsell_headline = 'Unlock Premium Features';
        $premium_upsell_text = 'Upgrade to Premium to save Roth scenarios in a local encrypted vault on this browser, compare scenarios, and export PDF and CSV reports.';
        include(__DIR__ . '/../includes/premium-upsell-banner.php');
        ?>
        <?php endif; ?>
    </div>

    <style>
        .result-takeaway { margin: 18px 0 26px; padding: 18px 20px; border-left: 5px solid #1d4ed8; border-radius: 10px; background: #eff6ff; color: #334155; line-height: 1.55; }
        .result-takeaway strong { display: block; margin-bottom: 4px; color: #173f8a; font-size: 1.05rem; }
    </style>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="../js/share-results.js"></script>
    <script src="../js/lib/url-prefill.js"></script>
    <script src="../js/explain-results-modal.js"></script>
    <script>
    const isPremiumUser = <?php echo $isPremium ? 'true' : 'false'; ?>;
    window.rbVaultAccountKey = <?php
        if (!empty($_SESSION['user_id'])) {
            echo json_encode('user:' . (int) $_SESSION['user_id']);
        } elseif (!empty($_SESSION['calcforadvisors_subscriber_id'])) {
            echo json_encode('cfa:' . (int) $_SESSION['calcforadvisors_subscriber_id']);
        } else {
            echo json_encode('');
        }
    ?>;
    </script>
    <script src="engine.js?v=<?php echo urlencode((string) @filemtime(__DIR__ . '/engine.js')); ?>"></script>
    <script src="calculator.js?v=<?php echo urlencode((string) @filemtime(__DIR__ . '/calculator.js')); ?>"></script>
    <script src="../js/lib/hash-wasm-4.13.0/argon2.umd.min.js"></script>
    <script src="../js/vault/rb-vault.js"></script>
    <script src="../js/vault/rb-roth-vault.js"></script>
    <script src="../js/vault/rb-vault-lock-signal.js"></script>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/calculator-footer.php'; ?>
</body>
</html>
