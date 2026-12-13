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

  function updateSpouseFields() {
    const married = isMarried();
    field('spouseAgeWrap').style.display = married ? 'block' : 'none';
    field('spouseSsWrap').style.display = married ? 'block' : 'none';
    field('spouseAge').required = married;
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
      withdrawalMode: 'rate',
      annualPortfolioWithdrawalRate: 0,
      targetAfterTaxSpending: 0,
      targetMarginalRate: 12,
      taxPaymentSource: 'taxable',
      taxableAccount: OUTSIDE_TAX_RESERVE,
      taxableCostBasis: OUTSIDE_TAX_RESERVE,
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
      'The tax on the conversion is paid with money outside the IRA. That money is not one of the balances you entered, and selling it does not create a capital gain in this comparison.',
      'Income and tax brackets rise by 2.5% a year. A dollar of tax this year is counted the same as a dollar of tax later.',
      'A taxable brokerage account, investment dividends, and one spouse dying first are not included. Use the full calculator for those.'
    ];
  }

  function drawChart(result) {
    const canvas = document.getElementById('simpleTaxChart');
    if (!canvas || !window.Chart) return;
    if (window.simpleTaxChart) window.simpleTaxChart.destroy();
    window.simpleTaxChart = new Chart(canvas, {
      type: 'line',
      data: {
        labels: result.withConversion.yearlyData.map(function (row) { return row.age; }),
        datasets: [
          {
            label: 'If you convert',
            data: result.withConversion.yearlyData.map(function (row) { return Math.round(row.totalTaxesPaid); }),
            borderColor: '#059669',
            backgroundColor: 'transparent',
            tension: 0.1
          },
          {
            label: 'If you do not convert',
            data: result.withoutConversion.yearlyData.map(function (row) { return Math.round(row.totalTaxesPaid); }),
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
            title: { display: true, text: 'Total tax paid so far' },
            ticks: { callback: function (value) { return money(value); } }
          }
        }
      }
    });
  }

  function showResult(result) {
    const savings = result.taxSavings;
    const better = savings > 0;
    const summary = better
      ? 'Converting pays about ' + money(savings) + ' less tax over this plan than leaving the IRA alone.'
      : savings < 0
        ? 'Converting pays about ' + money(Math.abs(savings)) + ' more tax over this plan than leaving the IRA alone.'
        : 'Converting and leaving the IRA alone pay about the same tax over this plan.';
    const crossover = result.breakEvenAge
      ? ' The converting path has a lower total tax bill starting at age ' + result.breakEvenAge + '.'
      : '';
    const difference = better
      ? money(savings) + ' less if you convert'
      : savings < 0
        ? money(Math.abs(savings)) + ' more if you convert'
        : 'About the same';
    const box = document.getElementById('simpleResults');
    box.style.display = 'block';
    box.innerHTML = ''
      + '<div class="info-box" style="margin-bottom:25px;">'
      + '<h2 style="margin-top:0;">' + summary + crossover + '</h2>'
      + '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:15px;margin-top:15px;">'
      + '<div><strong>Tax if you convert</strong><br>' + money(result.withConversion.totalTaxesPaid) + '</div>'
      + '<div><strong>Tax if you do not convert</strong><br>' + money(result.withoutConversion.totalTaxesPaid) + '</div>'
      + '<div><strong>Difference</strong><br>' + difference + '</div>'
      + '</div></div>'
      + '<div class="chart-section" style="margin-bottom:30px;"><h3>Total tax paid over time</h3><div class="chart-wrapper"><canvas id="simpleTaxChart"></canvas></div></div>'
      + '<div class="info-box"><h3>What this comparison leaves out</h3><ul>'
      + assumptions().map(function (line) { return '<li>' + line + '</li>'; }).join('')
      + '</ul><p style="margin-bottom:0;"><a href="/roth-conv/">Open the full calculator</a> to change those details.</p></div>';
    drawChart(result);
    box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function showError(message) {
    const box = document.getElementById('simpleResults');
    box.style.display = 'block';
    box.innerHTML = '<div class="info-box"><p style="margin:0;">' + message + '</p></div>';
  }

  document.addEventListener('DOMContentLoaded', function () {
    updateSpouseFields();
    field('filingStatus').addEventListener('change', updateSpouseFields);
    field('simpleRothForm').addEventListener('submit', function (event) {
      event.preventDefault();
      try {
        showResult(window.RothEngine.runRothAnalysis(inputs()));
      } catch (error) {
        showError(error && error.message ? error.message : 'Check the ages and amounts, then try again.');
      }
    });
  });
})();
