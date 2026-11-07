<p>Good day, Mr./Ms. {{ $examinee->name }}:</p>

<p>
    We are pleased to inform you that your schedule for the <strong>Computerized Examination (COMEX) [{{ $examinee->schedule->exam_type->label() }}]</strong>
    on <strong>{{ $examinee->schedule->exam_date->format('F j, Y') }}</strong> is now <strong>CONFIRMED</strong>.
</p>

<p>
    Please be at the CSC Regional Office VIII in Palo, Leyte not later than 8:30 AM on the day of your exam.
    Do not forget to bring the following:
</p>
<ol>
    <li>Proof of payment;</li>
    <li>One (1) original and one (1) photocopy of a valid ID;</li>
    <li>Black ballpens.</li>
</ol>

<p><strong>Important Reminders:</strong></p>
<ul>
    <li>Calculators and other gadgets are not allowed.</li>
    <li>Wear proper attire. A plain white shirt/top is recommended. No sleeveless tops, shorts, ripped jeans or slippers.</li>
    <li>Long hair must be tied up.</li>
    <li>No unauthorized materials are allowed in the exam room.</li>
    <li>Face masks are optional but recommended for vulnerable individuals.</li>
</ul>

<p>
    You must also create a COMEX account at <a href="https://comex.csc.gov.ph">comex.csc.gov.ph</a> the day before your exam (not earlier).
    Your exam slot and payment will be forfeited if you fail to do so.
</p>

<p>For assistance, contact the CSC RO VIII Examination Services Division at (053) 832-2955.</p>

<p>Thank you.</p>

<p>
    <strong>Examination Services Division</strong><br>
    Civil Service Commission Regional Office VIII<br>
    Government Center, Palo, Leyte
</p>