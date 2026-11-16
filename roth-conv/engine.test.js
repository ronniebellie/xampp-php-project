'use strict';
const assert = require('assert');
const engine = require('./engine.js');

function close(actual, expected, tolerance=1) {
  assert.ok(Math.abs(actual-expected)<=tolerance, `expected ${actual} to be within ${tolerance} of ${expected}`);
}

// 2026 MFJ: $24,800 at 10%, then $76,000 at 12%.
close(engine.progressiveTax(100800, engine.bracketsFor(2026,'married',0)), 11600, .01);

// Publication 915-style Social Security examples and caps.
close(engine.taxableSocialSecurity(40000, 0, 0, 'married'), 0, .01);
close(engine.taxableSocialSecurity(40000, 100000, 0, 'married'), 34000, .01);

// The enhanced senior deduction exists through 2028, phases out, then expires.
const d2026=engine.deductionFor(2026,'married',[69,69],200000,0);
assert.ok(d2026.enhancedSenior>0 && d2026.enhancedSenior<12000);
assert.strictEqual(engine.deductionFor(2029,'married',[72,72],100000,0).enhancedSenior,0);

const base={currentAge:69,spouseAge:69,lifeExpectancy:90,survivorLifeExpectancy:95,filingStatus:'married',
  traditionalIRA:1180000,rothIRA:185000,taxableAccount:500000,taxableCostBasis:350000,
  socialSecuritySelf:55000,socialSecuritySpouse:55000,otherOrdinaryIncome:0,
  annualOrdinaryInvestmentIncome:10000,annualLongTermGains:5000,
  targetAfterTaxSpending:110000,withdrawalMode:'target_after_tax',withdrawalOrder:'traditional_to_bracket_then_roth',
  targetMarginalRate:12,taxPaymentSource:'taxable',conversionAmount:25000,conversionYears:10,
  returnRate:7,taxableReturnRate:5,inflationRate:2.5,discountRate:5,includeIrmaa:true,includeNiit:true,medicareStartAge:65};

const result=engine.runRothAnalysis(base);
// Headline conversion cost must be identical to the first-row scenario difference.
close(result.conversionTaxCost,result.withConversion.yearlyData[0].allInTax-result.withoutConversion.yearlyData[0].allInTax,.01);
// Taxes funded from brokerage must reduce brokerage wealth relative to an otherwise identical Roth-funded run.
const fundingCase={...base,lifeExpectancy:69,survivorLifeExpectancy:69,
  socialSecuritySelf:0,socialSecuritySpouse:0,annualOrdinaryInvestmentIncome:0,annualLongTermGains:0,
  targetAfterTaxSpending:0,conversionAmount:100000};
const taxableFunded=engine.runRothAnalysis(fundingCase);
const rothFunded=engine.runRothAnalysis({...fundingCase,taxPaymentSource:'roth'});
assert.ok(taxableFunded.withConversion.finalTaxableBalance<rothFunded.withConversion.finalTaxableBalance);
// RMD uses the prior year-end balance, without first applying the current year's return.
const rmdResult=engine.runRothAnalysis({...base,currentAge:73,spouseAge:73,lifeExpectancy:73,survivorLifeExpectancy:73,returnRate:7,conversionAmount:0,conversionYears:1,targetAfterTaxSpending:0});
close(rmdResult.withoutConversion.yearlyData[0].rmd,1180000/26.5,.01);
const youngerRmd=engine.runRothAnalysis({...base,currentAge:66,spouseAge:66,lifeExpectancy:75,survivorLifeExpectancy:75,returnRate:0,conversionAmount:0,conversionYears:1,targetAfterTaxSpending:0});
assert.strictEqual(youngerRmd.withoutConversion.yearlyData.find(r=>r.age===74).rmd,0);
assert.ok(youngerRmd.withoutConversion.yearlyData.find(r=>r.age===75).rmd>0);
const transition1959=engine.runRothAnalysis({...base,currentAge:67,spouseAge:67,lifeExpectancy:75,survivorLifeExpectancy:75,returnRate:0,conversionAmount:0,conversionYears:1,targetAfterTaxSpending:0});
assert.strictEqual(transition1959.withoutConversion.yearlyData.find(r=>r.age===74).rmd,0);
assert.ok(transition1959.withoutConversion.yearlyData.find(r=>r.age===75).rmd>0);
for (const currentAge of [null,undefined,'',NaN,73.5,-1,true]) assert.throws(()=>engine.runRothAnalysis({...base,currentAge}),/integer owner ages/);
assert.throws(()=>engine.runRothAnalysis({...base,currentAge:121,spouseAge:121,lifeExpectancy:122,survivorLifeExpectancy:122}),/Unsupported Table III/);
// The survivor switches to single in the year after death and receives one Social Security benefit.
const widow=engine.runRothAnalysis({...base,deathAge:79});
const deathRow=widow.withConversion.yearlyData.find(r=>r.age===79);
const nextRow=widow.withConversion.yearlyData.find(r=>r.age===80);
assert.strictEqual(deathRow.filingStatus,'married');
assert.strictEqual(nextRow.filingStatus,'single');
assert.ok(nextRow.socialSecurity<deathRow.socialSecurity);
// Both alternatives request the same target; actual funding can differ.
close(widow.withConversion.totalRequestedSpending,widow.withoutConversion.totalRequestedSpending,.01);

console.log('Roth engine tests passed');

// Multi-phase conversion headroom, including contribution deposits and SS timing.
const phases={currentAge:60,spouseAge:60,lifeExpectancy:70,filingStatus:'married',
  retirementAge:65,earnedIncome:150000,annualPreTaxContribution:20000,
  otherOrdinaryIncome:0,socialSecuritySelf:40000,socialSecuritySpouse:20000,
  socialSecurityClaimingAge:70,spouseClaimingAge:70,
  traditionalIRA:2000000,rothIRA:0,taxableAccount:1000000,taxableCostBasis:1000000,
  conversionStrategy:'bracket',targetMarginalRate:22,conversionStartAge:60,conversionEndAge:69,
  returnRate:0,taxableReturnRate:0,inflationRate:0,targetAfterTaxSpending:0,includeIrmaa:false};
const multi=engine.runRothAnalysis(phases);
const rows=multi.withConversion.yearlyData;
assert.ok(rows.find(r=>r.age===65).conversion>rows[0].conversion);
assert.strictEqual(rows.find(r=>r.age===65).earnedIncome,0);
assert.strictEqual(rows.find(r=>r.age===65).preTaxContribution,0);
assert.strictEqual(rows.find(r=>r.age===69).socialSecurity,0);
assert.strictEqual(rows.find(r=>r.age===70).socialSecurity,60000);
assert.strictEqual(rows.find(r=>r.age===70).conversion,0);
close(rows[0].taxableIncome,211400,.01);
const noContribution=engine.runRothAnalysis({...phases,annualPreTaxContribution:0});
close(rows[0].conversion-noContribution.withConversion.yearlyData[0].conversion,20000,.01);
// Delayed windows, exhausted balances, and taxable SS feedback.
const delayed=engine.runRothAnalysis({...phases,conversionStartAge:65});
assert.ok(delayed.withConversion.yearlyData.filter(r=>r.age<65).every(r=>r.conversion===0));
const ssFill=engine.runRothAnalysis({...phases,currentAge:65,spouseAge:65,socialSecurityClaimingAge:62,spouseClaimingAge:62});
close(ssFill.withConversion.yearlyData[0].taxableIncome,211400,.01);
const exhausted=engine.runRothAnalysis({...phases,traditionalIRA:100,earnedIncome:0,annualPreTaxContribution:0});
close(exhausted.totalConverted,100,.01);
assert.ok(exhausted.withConversion.yearlyData.every(r=>r.traditionalBalance>=0));
// Gross conversion distribution includes withholding; net amount enters Roth.
const one={...phases,lifeExpectancy:60,conversionStrategy:'fixed',conversionAmount:100000,
  earnedIncome:0,annualPreTaxContribution:0};
const outside=engine.runRothAnalysis(one),inside=engine.runRothAnalysis({...one,taxPaymentSource:'traditional'});
const ir=inside.withConversion.yearlyData[0],or=outside.withConversion.yearlyData[0];
close(ir.rothBalance,100000-ir.conversionWithheld,.01);
close(or.rothBalance,100000,.01);
close(or.taxableBalance,1000000-or.taxesPaid,.01);
close(ir.traditionalBalance,one.traditionalIRA-100000,.01);
close(ir.beginningAssets+ir.externalIncome-ir.taxesPaid-ir.spending+ir.preTaxContribution,
  ir.traditionalBalance+ir.rothBalance+ir.taxableBalance,.01);
for(const scenario of [multi.withConversion,multi.withoutConversion])for(const r of scenario.yearlyData){
  close(r.netTaxAdjustedWealth,r.endingTraditionalAfterTax+r.rothBalance+r.taxableBalance,.01);
}
// Either spouse can die first, with filing preserved through the death year.
for(const [lifeExpectancy,survivorLifeExpectancy,survivorAge] of [[65,70,66],[70,65,66]]){
  const both=engine.runRothAnalysis({...phases,modelLongevity:true,lifeExpectancy,survivorLifeExpectancy});
  const yr=both.withConversion.yearlyData;
  assert.strictEqual(yr.find(r=>r.age===65).filingStatus,'married');
  assert.strictEqual(yr.find(r=>r.age===66).filingStatus,'single');
  assert.strictEqual(yr.find(r=>r.age===66).survivorAge,survivorAge);
  assert.strictEqual(yr.at(-1).age,70);
}
assert.throws(()=>engine.runRothAnalysis({...phases,conversionEndAge:59}),/end age/);
console.log('Multi-phase Roth tests passed');
// Conversion MAGI affects Medicare two years later, including the initial years.
const lookbackCase=engine.runRothAnalysis({...one,currentAge:65,spouseAge:65,lifeExpectancy:68,includeIrmaa:true,conversionYears:1,conversionStartAge:65,conversionEndAge:65,conversionAmount:400000});
const medicareRows=lookbackCase.withConversion.yearlyData;
assert.strictEqual(medicareRows[0].irmaa,0);
assert.strictEqual(medicareRows[1].irmaa,0);
assert.ok(medicareRows[2].irmaa>0);
for(const analysis of [result,multi,inside,outside,lookbackCase])for(const projection of [analysis.withConversion,analysis.withoutConversion])for(const r of projection.yearlyData){
  close(r.beginningAssets+r.preTaxContribution+r.externalIncome+r.investmentReturn-r.taxesPaid-r.fundedSpending,
    r.traditionalBalance+r.rothBalance+r.taxableBalance,.02);
  close(Object.values(r.taxFunding).reduce((s,v)=>s+v,0),r.taxesPaid,.02);
}
console.log('Annual asset and tax funding reconciliation passed');

const blankWindow=engine.runRothAnalysis({...one,conversionStartAge:'',conversionEndAge:'',conversionYears:5});
assert.strictEqual(blankWindow.conversionStartAge,60);
assert.strictEqual(blankWindow.conversionEndAge,64);
