"""Emails for the context panel cases (docs/CONTEXT-PANEL.md), sent to GreenMail's SMTP on localhost:3025.

    python3 -I dev/context/seed_mail.py <proposal id> <invoice ref> [to address]

1. Dana replies to the proposal's email (tracking id pro<id> in In-Reply-To): the proposal, and its order (linked).
2. ap@acme.test (unknown address, Acme's domain) asks about the invoice by its ref in the subject.
3. A personal address with nothing in Dolibarr: the empty panel.
4. A reply to a reply we sent (links.php): the proposal, found up the thread through the link row.
5. A reply to an email filed on the invoice (links.php): the invoice, through its agenda event.
"""
import smtplib
import sys
from email.message import EmailMessage
from email.utils import formatdate, make_msgid

propal_id, invoice_ref = sys.argv[1], sys.argv[2]
to = sys.argv[3] if len(sys.argv) > 3 else 'ctx@convomail.test'
proposal_msgid = '<1765200000.1.swiftmailer-dolibarr-pro%s@ctxtest>' % propal_id

cases = [
    ('Dana Rivera <dana.rivera@acme.test>', 'Re: Your quote for the oxygen meters', proposal_msgid, proposal_msgid,
     'Thanks, the quote looks good. We will sign it this week.'),
    ('Accounts payable <ap@acme.test>', 'Question about invoice %s' % invoice_ref, None, None,
     'Could you send the invoice again with our PO number?'),
    ('Sam <sam.friend@gmail.com>', 'Lunch on Friday?', None, None, 'Are you free?'),
    ('Dana Rivera <dana.rivera@acme.test>', 'Re: Re: Your quote for the oxygen meters', '<ctx-ourreply-1@convomail.test>',
     '<ctx-ourreply-1@convomail.test>', 'One more question about delivery.'),
    ('Dana Rivera <dana.rivera@acme.test>', 'Re: Remittance', '<ctx-invoice-mail-1@convomail.test>',
     '<ctx-invoice-mail-1@convomail.test>', 'Payment goes out on Monday.'),
]

with smtplib.SMTP('localhost', 3025) as smtp:
    for sender, subject, inreplyto, references, body in cases:
        msg = EmailMessage()
        msg['From'] = sender
        msg['To'] = to
        msg['Subject'] = subject
        msg['Date'] = formatdate(localtime=True)
        msg['Message-ID'] = make_msgid(domain='ctxtest.local')
        if inreplyto:
            msg['In-Reply-To'] = inreplyto
        if references:
            msg['References'] = references
        msg.set_content(body)
        smtp.send_message(msg)
        print('sent:', subject)
