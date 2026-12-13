// Simple Roth comparison. The extra settings are fixed so this page can use the same engine as the full calculator.
(function () {
  const OUTSIDE_TAX_RESERVE = 100000000;

  function money(amount) {
    const rounded = Math.round(amount || 0);
    const sign = rounded < 0 ? '-' : '';
    return sign + '$' + Math.abs(rounded).toLocaleString();
  }

  function field(id) {
    return document.getElementById(id);
  }

  function isMarried() {
    return field('filingStatus').value === 'married';
  }

  function payFromIra() {
    return field('taxPaymentSource').value === 'traditional';
  }

  function spendingChoice() {
    return field('spendingChoice').value;
  }

  function guaranteedIncome() {
    const spouse = isMarried() ? (Number(field('socialSecuritySpouse').value) || 0) : 0;
    return (Number(field('socialSecuritySelf').value) || 0) + spouse + (Number(field('otherOrdinaryIncome').value) || 0);
  }

  function yearlySpending() {
    if (spendingChoice() === 'dollars') return Math.max(0, Number(field('yearlySpending').value) || 0);
    if (spendingChoice() === 'percent') {
      const percent = Math.max(0, Number(field('withdrawalPercent').value) || 0);
      const iras = (Number(field('traditionalIRA').value) || 0) + (Number(field('rothIRA').value) || 0);
      // The engine lets Social Security and pension cover the spending target.
      // This percent is withdrawn from the IRAs, so that income is added back.
      return iras * percent / 100 + guaranteedIncome();
    }
    return 0;
  }

  function updateSpendingFields() {
    const choice = spendingChoice();
    field('yearlySpendingWrap').style.display = choice === 'dollars' ? 'block' : 'none';
    field('withdrawalPercentWrap').style.display = choice === 'percent' ? 'block' : 'none';
    field('spendingHelp').textContent = choice === 'dollars'
      ? 'Social Security and pension count toward this spending. Required withdrawals count too. Anything still needed comes from the traditional IRA, then the Roth IRA.'
      : choice === 'percent'
        ? 'This percent of today’s traditional IRA plus Roth IRA is withdrawn from the IRAs. It rises 2.5% a year. Social Security and pension do not reduce it. A required withdrawal counts as part of it.'
        : choice === 'none'
          ? 'Only the required withdrawals leave the IRA.'
          : '';
  }

  function updateSpouseFields() {
    const married = isMarried();
    field('spouseAgeWrap').style.display = married ? 'block' : 'none';
    field('spouseSsWrap').style.display = married ? 'block' : 'none';
    field('spouseAge').required = married;
  }

  function updatePaymentHelp() {
    const source = field('taxPaymentSource').value;
    if (!source) {
      field('conversionAmountHelp').textContent = 'You pay tax on this amount in the year you convert it.';
      field('taxPaymentHelp').textContent = '';
      return;
    }
    const fromIra = source === 'traditional';
    field('conversionAmountHelp').textContent = fromIra
      ? 'This amount leaves the traditional IRA. Part of it pays the tax, so less than this amount lands in the Roth IRA.'
      : 'The full amount goes into the Roth IRA. You pay tax on it in the year you convert it.';
    field('taxPaymentHelp').textContent = fromIra
      ? 'Part of the withdrawal pays the tax, so you do not need a separate pile of cash. Social Security and pension cash are still received, but the tax on the conversion comes out of the IRA.'
      : 'Social Security and pension cash are used first. If that is not enough, the rest comes from this other money. The IRA balances do not shrink by the tax.';
  }

  function inputs() {
    const married = isMarried();
    return {
      currentAge: field('currentAge').value,
      spouseAge: married ? field('spouseAge').value : '',
      filingStatus: field('filingStatus').value,
      retirementAge: '',
      lifeExpectancy: field('lifeExpectancy').value,
      traditionalIRA: field('traditionalIRA').value,
      rothIRA: field('rothIRA').value || 0,
      socialSecuritySelf: field('socialSecuritySelf').value || 0,
      socialSecuritySpouse: married ? (field('socialSecuritySpouse').value || 0) : 0,
      socialSecurityClaimingAge: 62,
      spouseClaimingAge: 62,
      otherOrdinaryIncome: field('otherOrdinaryIncome').value || 0,
      earnedIncome: 0,
      annualPreTaxContribution: 0,
      conversionStrategy: 'fixed',
      conversionAmount: field('conversionAmount').value || 0,
      conversionYears: field('conversionYears').value || 1,
      conversionStartAge: '',
      conversionEndAge: '',
      returnRate: field('returnRate').value,
      taxableReturnRate: 0,
      inflationRate: 2.5,
      discountRate: 0,
      withdrawalMode: yearlySpending() > 0 ? 'target_after_tax' : 'rate',
      annualPortfolioWithdrawalRate: 0,
      targetAfterTaxSpending: yearlySpending(),
      withdrawalOrder: 'traditional_then_roth',
      targetMarginalRate: 12,
      taxPaymentSource: payFromIra() ? 'traditional' : 'taxable',
      taxableAccount: payFromIra() ? 0 : OUTSIDE_TAX_RESERVE,
      taxableCostBasis: payFromIra() ? 0 : OUTSIDE_TAX_RESERVE,
      includeIrmaa: true,
      includeNiit: false,
      medicareStartAge: 65,
      modelLongevity: false,
      deathAge: 0
    };
  }

  function assumptions() {
    return [
      'You are treated as already retired, so wages and new 401(k) contributions are not included.',
      'Social Security is the amount before Medicare is withheld. It starts immediately if you are already 62 or older, and at age 62 if you are younger. The standard Medicare premium is not subtracted. Medicare’s extra IRMAA charge is included.',
      payFromIra()
        ? 'The tax on the conversion is taken out of the traditional IRA. Less than the amount you entered lands in the Roth IRA. That tax money is not put back into either IRA.'
        : 'The tax on the conversion is paid with other money, such as checking, savings, or a brokerage account. That money is not one of the balances you entered, and spending it does not create a taxable gain in this comparison.',
      'Income and tax brackets rise by 2.5% a year. A dollar of tax this year is counted the same as a dollar of tax later.',
      'The balance chart is the traditional IRA plus the Roth IRA after each year’s growth. ' + (spendingChoice() === 'percent'
        ? 'The percent is withdrawn from the IRAs and rises 2.5% a year. Social Security and pension do not reduce it. Required withdrawals count as part of it.'
        : spendingChoice() === 'dollars'
          ? 'Spending and required withdrawals have already left the accounts. Social Security and pension count toward the dollar amount first.'
          : 'Only required withdrawals have left the traditional IRA.') + ' This chart does not show that cash, and it does not invest it again.',
      'A taxable brokerage account, investment dividends, and one spouse dying first are not included. Use the full calculator for those.'
    ];
  }

  let taxChart = null;
  let balanceChart = null;

  function iraTotal(row) {
    return (row.traditionalBalance || 0) + (row.rothBalance || 0);
  }

  function endingBalances(scenario) {
    const last = scenario.yearlyData[scenario.yearlyData.length - 1];
    return {
      age: last.age,
      traditional: last.traditionalBalance,
      roth: last.rothBalance,
      total: iraTotal(last)
    };
  }

  function drawLineChart(canvasId, yTitle, labels, withValues, withoutValues, chart) {
    const canvas = document.getElementById(canvasId);
    if (!canvas || !window.Chart) return chart;
    if (chart) chart.destroy();
    return new Chart(canvas, {
      type: 'line',
      data: {
        labels: labels,
        datasets: [
          {
            label: 'If you convert',
            data: withValues,
            borderColor: '#059669',
            backgroundColor: 'transparent',
            tension: 0.1
          },
          {
            label: 'If you do not convert',
            data: withoutValues,
            borderColor: '#b91c1c',
            backgroundColor: 'transparent',
            tension: 0.1
          }
        ]
      },
      options: {
        responsive: true,
        plugins: {
          legend: { position: 'top' },
          tooltip: {
            callbacks: {
              label: function (item) {
                return item.dataset.label + ': ' + money(item.parsed.y);
              }
            }
          }
        },
        scales: {
          x: { title: { display: true, text: 'Your age' } },
          y: {
            title: { display: true, text: yTitle },
            ticks: { callback: function (value) { return money(value); } }
          }
        }
      }
    });
  }

  function drawCharts(result) {
    const labels = result.withConversion.yearlyData.map(function (row) { return row.age; });
    taxChart = drawLineChart(
      'simpleTaxChart',
      'Total tax paid so far',
      labels,
      result.withConversion.yearlyData.map(function (row) { return Math.round(row.totalTaxesPaid); }),
      result.withoutConversion.yearlyData.map(function (row) { return Math.round(row.totalTaxesPaid); }),
      taxChart
    );
    balanceChart = drawLineChart(
      'simpleBalanceChart',
      'Traditional IRA plus Roth IRA',
      labels,
      result.withConversion.yearlyData.map(function (row) { return Math.round(iraTotal(row)); }),
      result.withoutConversion.yearlyData.map(function (row) { return Math.round(iraTotal(row)); }),
      balanceChart
    );
  }

  function comparePhrase(gap, moreText, lessText) {
    if (Math.abs(gap) < 1) return 'about the same amount';
    return money(Math.abs(gap)) + (gap > 0 ? moreText : lessText);
  }

  function balanceDetail(balances) {
    return money(balances.total) + '<br><span style="color:#555;font-size:0.95em;">Traditional ' + money(balances.traditional) + ' · Roth ' + money(balances.roth) + '</span>';
  }

  function showResult(result) {
    const withBalances = endingBalances(result.withConversion);
    const withoutBalances = endingBalances(result.withoutConversion);
    const savings = result.taxSavings;
    const gapNote = spendingChoice() === 'percent'
      ? 'That percent is withdrawn from the IRAs and rises 2.5% a year. Social Security and pension do not reduce it. Required withdrawals count as part of it, and that cash is not invested again in this comparison.'
      : spendingChoice() === 'dollars'
        ? 'That difference includes spending and required withdrawals. Spending comes out of the traditional IRA first, then the Roth IRA, after Social Security and pension are counted. That cash is not invested again in this comparison.'
        : payFromIra()
          ? 'Part of that difference is tax taken out of the traditional IRA, and part is required withdrawals. Neither is invested again in this comparison.'
          : 'Most of that difference is required withdrawals, which leave the traditional IRA and are not invested again in this comparison. The conversion tax is paid with other money, so it does not reduce these IRA balances.';
    const summary = 'At age ' + withBalances.age + ', the IRAs still hold ' + money(withBalances.total) + ' if you convert and ' + money(withoutBalances.total) + ' if you do not. ' + gapNote + ' Converting pays ' + comparePhrase(savings, ' less tax', ' more tax') + ' over this plan.';
    const crossover = result.breakEvenAge
      ? ' The converting path has a lower total tax bill starting at age ' + result.breakEvenAge + '.'
      : '';
    const box = document.getElementById('simpleResults');
    box.style.display = 'block';
    box.innerHTML = ''
      + '<div class="info-box" style="margin-bottom:25px;">'
      + '<h2 style="margin-top:0;">' + summary + crossover + '</h2>'
      + '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:15px;margin-top:15px;">'
      + '<div><strong>IRAs if you convert</strong><br>' + balanceDetail(withBalances) + '</div>'
      + '<div><strong>IRAs if you do not convert</strong><br>' + balanceDetail(withoutBalances) + '</div>'
      + '<div><strong>Tax if you convert</strong><br>' + money(result.withConversion.totalTaxesPaid) + '</div>'
      + '<div><strong>Tax if you do not convert</strong><br>' + money(result.withoutConversion.totalTaxesPaid) + '</div>'
      + '</div></div>'
      + '<div class="chart-section" style="margin-bottom:30px;"><h3>IRA balances over time</h3><p style="color:#444;">' + (spendingChoice() === 'percent'
        ? 'This is the traditional IRA plus the Roth IRA after each year’s growth. The percent is withdrawn from the IRAs and rises 2.5% a year. Social Security and pension do not reduce it. Required withdrawals count as part of it. This chart does not show that cash, and it does not invest it again.'
        : spendingChoice() === 'dollars'
          ? 'This is the traditional IRA plus the Roth IRA after each year’s growth. Spending and required withdrawals have already left the accounts. Social Security and pension count toward spending first. This chart does not show that cash, and it does not invest it again.'
          : 'This is the traditional IRA plus the Roth IRA after each year’s growth. Required withdrawals have already left the traditional IRA. This chart does not show that cash, and it does not invest it again.') + ' Roth dollars can be withdrawn without federal income tax. Traditional dollars are still taxed when they come out.</p><div class="chart-wrapper"><canvas id="simpleBalanceChart"></canvas></div></div>'
      + '<div class="chart-section" style="margin-bottom:30px;"><h3>Total tax paid over time</h3><div class="chart-wrapper"><canvas id="simpleTaxChart"></canvas></div></div>'
      + '<div class="info-box"><h3>What this comparison leaves out</h3><ul>'
      + assumptions().map(function (line) { return '<li>' + line + '</li>'; }).join('')
      + '</ul><p style="margin-bottom:0;"><a href="/roth-conv/">Open the full calculator</a> to change those details.</p></div>';
    drawCharts(result);
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function showError(message) {
    const box = document.getElementById('simpleResults');
    box.style.display = 'block';
    box.innerHTML = '<div class="info-box"><p style="margin:0;">' + message + '</p></div>';
  }

  document.addEventListener('DOMContentLoaded', function () {
    updateSpouseFields();
    updatePaymentHelp();
    updateSpendingFields();
    field('filingStatus').addEventListener('change', updateSpouseFields);
    field('taxPaymentSource').addEventListener('change', updatePaymentHelp);
    field('spendingChoice').addEventListener('change', updateSpendingFields);
    field('simpleRothForm').addEventListener('submit', function (event) {
      event.preventDefault();
      if (!spendingChoice()) {
        showError('Pull down to choose how much you spend each year.');
        return;
      }
      if (!field('taxPaymentSource').value) {
        showError('Pull down to choose where the tax money comes from.');
        return;
      }
      try {
        showResult(window.RothEngine.runRothAnalysis(inputs()));
      } catch (error) {
        showError(error && error.message ? error.message : 'Check the ages and amounts, then try again.');
      }
    });
  });
})();
