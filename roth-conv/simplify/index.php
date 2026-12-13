<?php
require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/session_bootstrap.php';
rb_session_start();
require_once __DIR__ . '/../../includes/db_config.php';
require_once __DIR__ . '/../../includes/has_premium_access.php';
$isLoggedIn = isset($_SESSION['user_id']) || !empty($_SESSION['calcforadvisors_subscriber_id']);
$isPremium = has_premium_access();
$back_link_default_href = '/roth-conv/';
$back_link_default_text = '← Full Roth conversion calculator';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <?php include(__DIR__ . '/../../includes/analytics.php'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="A simple Roth conversion comparison. Enter your age, IRA balances, Social Security, and a yearly conversion amount.">
    <title>Simple Roth Conversion Calculator</title>
    <?php $og_title = $ld_name = 'Simple Roth Conversion Calculator'; $og_description = $ld_description = 'Compare converting a set amount of a traditional IRA to a Roth each year with leaving the IRA alone.'; include(__DIR__ . '/../../includes/og-twitter-meta.php'); include(__DIR__ . '/../../includes/json-ld-softwareapp.php'); ?>
    <link rel="stylesheet" href="../../css/styles.css">
</head>
<body>
    <?php include(__DIR__ . '/../../includes/premium-banner-include.php'); ?>
    <div class="wrap">
        <?php include(__DIR__ . '/../../includes/back-link-include.php'); ?>
        <header>
            <h1>Simple Roth Conversion Calculator</h1>
            <p class="sub">Compare the tax you pay and the money left in the IRAs if you convert a set amount each year.</p>
        </header>
        <div class="info-box-blue" style="margin-bottom: 30px;">
            <p style="margin-bottom: 0;">This page asks only for the basics. It uses the same tax math as the <a href="/roth-conv/">full Roth conversion calculator</a>. The notes under the result say which details were left out.</p>
        </div>
        <div class="info-box-blue" style="margin-bottom: 30px;">
            <h2>Sequence of returns risk</h2>
            <p style="margin-bottom: 0;">The growth rate you enter is applied every year. Real investment returns do not arrive in a smooth line. A stretch of poor returns early on, while money is being withdrawn, can leave a much smaller balance than this result, even when the average return over the whole period matches the rate you entered.</p>
        </div>
        <form id="simpleRothForm">
            <h3>About you</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="currentAge" style="display:block;margin-bottom:5px;font-weight:600;">Your age</label>
                    <input type="number" id="currentAge" value="69" min="18" max="100" required style="width:100%;">
                </div>
                <div>
                    <label for="lifeExpectancy" style="display:block;margin-bottom:5px;font-weight:600;">Plan through age</label>
                    <input type="number" id="lifeExpectancy" value="95" min="60" max="120" required style="width:100%;">
                    <small style="color:#666;">The comparison stops at this age.</small>
                </div>
                <div>
                    <label for="filingStatus" style="display:block;margin-bottom:5px;font-weight:600;">Tax filing</label>
                    <select id="filingStatus" style="width:100%;">
                        <option value="married" selected>Married filing jointly</option>
                        <option value="single">Single</option>
                    </select>
                </div>
                <div id="spouseAgeWrap">
                    <label for="spouseAge" style="display:block;margin-bottom:5px;font-weight:600;">Spouse’s age</label>
                    <input type="number" id="spouseAge" value="69" min="18" max="120" style="width:100%;">
                </div>
            </div>

            <h3>Accounts</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="traditionalIRA" style="display:block;margin-bottom:5px;font-weight:600;">Traditional IRA balance ($)</label>
                    <input type="number" id="traditionalIRA" value="1000000" min="0" step="any" required style="width:100%;">
                    <small style="color:#666;">Money in a traditional IRA or 401(k) that has not been taxed yet.</small>
                </div>
                <div>
                    <label for="rothIRA" style="display:block;margin-bottom:5px;font-weight:600;">Roth IRA balance ($)</label>
                    <input type="number" id="rothIRA" value="30000" min="0" step="any" style="width:100%;">
                    <small style="color:#666;">Enter 0 if you do not have a Roth IRA yet.</small>
                </div>
                <div>
                    <label for="returnRate" style="display:block;margin-bottom:5px;font-weight:600;">Expected yearly growth (%)</label>
                    <input type="number" id="returnRate" value="5" min="0" max="20" step="0.1" required style="width:100%;">
                    <small style="color:#666;">How much you expect the IRA balances to grow each year before withdrawals.</small>
                </div>
            </div>

            <h3>Income you already receive</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="socialSecuritySelf" style="display:block;margin-bottom:5px;font-weight:600;">Your Social Security, before Medicare ($ per year)</label>
                    <input type="number" id="socialSecuritySelf" value="0" min="0" step="any" style="width:100%;">
                    <small style="color:#666;">Enter the full benefit before Medicare is withheld, not the smaller deposit. If you are under 62, this amount starts at age 62.</small>
                </div>
                <div id="spouseSsWrap">
                    <label for="socialSecuritySpouse" style="display:block;margin-bottom:5px;font-weight:600;">Spouse Social Security, before Medicare ($ per year)</label>
                    <input type="number" id="socialSecuritySpouse" value="0" min="0" step="any" style="width:100%;">
                    <small style="color:#666;">The full benefit before Medicare is withheld. If your spouse is under 62, this amount starts at age 62.</small>
                </div>
                <div>
                    <label for="otherOrdinaryIncome" style="display:block;margin-bottom:5px;font-weight:600;">Pension or other taxable income ($ per year)</label>
                    <input type="number" id="otherOrdinaryIncome" value="0" min="0" step="any" style="width:100%;">
                    <small style="color:#666;">Do not include Social Security, IRA withdrawals, or the Roth conversion.</small>
                </div>
            </div>

            <h3>Spending</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="spendingChoice" style="display:block;margin-bottom:5px;font-weight:600;">How much you spend each year</label>
                    <select id="spendingChoice" required style="width:100%;">
                        <option value="" selected>Pull down to choose.</option>
                        <option value="none">Only required withdrawals</option>
                        <option value="dollars">A yearly dollar amount, in today’s dollars</option>
                        <option value="percent">A percent of today’s IRA balance</option>
                    </select>
                    <small id="spendingHelp" style="color:#666;"></small>
                </div>
                <div id="yearlySpendingWrap" style="display:none;">
                    <label for="yearlySpending" style="display:block;margin-bottom:5px;font-weight:600;">Yearly spending, in today’s dollars ($)</label>
                    <input type="number" id="yearlySpending" value="0" min="0" step="any" style="width:100%;">
                    <small style="color:#666;">This amount rises 2.5% a year. Social Security and pension count toward it.</small>
                </div>
                <div id="withdrawalPercentWrap" style="display:none;">
                    <label for="withdrawalPercent" style="display:block;margin-bottom:5px;font-weight:600;">Percent of today’s IRA balance (%)</label>
                    <input type="number" id="withdrawalPercent" value="4" min="0" max="20" step="0.1" style="width:100%;">
                    <small style="color:#666;">4.3 means 4.3% of today’s traditional IRA plus Roth IRA is withdrawn from the IRAs in the first year. That dollar amount then rises 2.5% a year. Social Security and pension do not reduce this withdrawal.</small>
                </div>
            </div>

            <h3>The conversion</h3>
            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-bottom: 25px;">
                <div>
                    <label for="conversionAmount" style="display:block;margin-bottom:5px;font-weight:600;">Amount to convert each year ($)</label>
                    <input type="number" id="conversionAmount" value="50000" min="0" step="any" required style="width:100%;">
                    <small id="conversionAmountHelp" style="color:#666;">You pay tax on this amount in the year you convert it.</small>
                </div>
                <div>
                    <label for="conversionYears" style="display:block;margin-bottom:5px;font-weight:600;">Number of years</label>
                    <input type="number" id="conversionYears" value="5" min="1" max="40" required style="width:100%;">
                    <small style="color:#666;">Starting this year. The conversion stops sooner if the traditional IRA runs out.</small>
                </div>
                <div>
                    <label for="taxPaymentSource" style="display:block;margin-bottom:5px;font-weight:600;">Where the tax money comes from</label>
                    <select id="taxPaymentSource" required style="width:100%;">
                        <option value="" selected>Pull down to choose.</option>
                        <option value="taxable">Other money, such as checking, savings, or a brokerage account</option>
                        <option value="traditional">The traditional IRA</option>
                    </select>
                    <small id="taxPaymentHelp" style="color:#666;"></small>
                </div>
            </div>
            <div style="text-align:center;margin:30px 0;">
                <button type="submit" class="button" style="font-size:1.1em;padding:12px 30px;">Compare</button>
            </div>
        </form>
        <div id="simpleResults" style="display:none;"></div>
    </div>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="../engine.js?v=<?php echo urlencode((string) @filemtime(__DIR__ . '/../engine.js')); ?>"></script>
    <script src="calculator.js?v=<?php echo urlencode((string) @filemtime(__DIR__ . '/calculator.js')); ?>"></script>
    <?php include $_SERVER['DOCUMENT_ROOT'] . '/includes/calculator-footer.php'; ?>
</body>
</html>
