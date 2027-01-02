<?php
declare(strict_types=1);

use Modules\Analytics\Store;

/**
 * Privacy policy. Keep it true: if the site starts collecting something new
 * (ads, a new form, a new third party), update this page and its date.
 */
$retainMonths = (int) round(Store::IP_RETAIN_DAYS / 30.4);
$retainYears = (int) round(Store::RETAIN_DAYS / 365);
?>
<article class="privacy">
    <h1>Privacy policy</h1>
    <p class="privacy-updated">Last updated January 2, 2027</p>

    <p>
        This is a personal website. This page explains what it collects about you, why, and what you can do about it.
        If anything is unclear, use <strong>Contact me</strong> in the menu.
    </p>

    <h2 id="stats">Visitor stats</h2>
    <p>Each page sends a short report to this site, not to anyone else, so I can see how many people visit and what they read:</p>
    <ul>
        <li>the page you viewed, and the site that linked you here (only its name, such as google.com);</li>
        <li>campaign tags in the link you followed (utm_source and similar), if it had any;</li>
        <li>your approximate country, from Cloudflare (see below);</li>
        <li>your browser, operating system, type of device, screen width and language;</li>
        <li>how long the page was open and in use, and how far down you scrolled.</li>
    </ul>
    <p>What else is kept depends on your answer to the cookie banner:</p>
    <dl class="privacy-choices">
        <dt>If you accept</dt>
        <dd>
            A cookie with a random ID lets me recognise you when you come back, so I can count returning visitors.
            Your IP address and your browser's user-agent string are stored with the pages you view.
            IP addresses and user-agent strings are deleted after <?= $retainMonths ?> months.
        </dd>
        <dt>If you reject, or don't answer</dt>
        <dd>
            No cookie is set for stats and your IP address is not stored. To count you once per day, your IP address
            and browser are combined with a random key that is replaced every day and then deleted, so the result
            can't be traced back to you or linked across days.
        </dd>
    </dl>
    <p>
        Either way, to stop any one network from flooding the stats, your IP address on its own is combined with
        that day's random key and kept for one day. Page-view records are deleted after <?= $retainYears ?> years, only I can see them, and they are
        never sold or shared. You can change your answer at any time with <strong>Cookie settings</strong> at the
        bottom of each page.
    </p>

    <h2 id="cookies">Cookies</h2>
    <div class="privacy-table-wrap">
        <table class="privacy-table">
            <thead><tr><th>Cookie</th><th>What it's for</th><th>How long</th></tr></thead>
            <tbody>
                <tr>
                    <td><code><?= e(Core\Security::SESSION_NAME) ?></code></td>
                    <td>Your session: security tokens for forms, staying signed in to your account, and the quiz questions you've been asked. The site needs it to work.</td>
                    <td>Until you close your browser, or 30 days if you sign in</td>
                </tr>
                <tr>
                    <td><code><?= e(Core\Consent::COOKIE) ?></code></td>
                    <td>Remembers your answer to the cookie banner.</td>
                    <td><?= $retainMonths ?> months</td>
                </tr>
                <tr>
                    <td><code><?= e(Core\Consent::VISITOR_COOKIE) ?></code></td>
                    <td>Recognises you as a returning visitor. Only set if you accept.</td>
                    <td><?= $retainMonths ?> months</td>
                </tr>
                <tr>
                    <td><code><?= e(Core\Theme::COOKIE) ?></code></td>
                    <td>Remembers the colour theme you picked in the menu. Only set if you pick one.</td>
                    <td><?= $retainMonths ?> months</td>
                </tr>
            </tbody>
        </table>
    </div>
    <p>
        Videos on the projects page are embedded in YouTube's privacy-enhanced mode, which sets no cookies until you
        press play. After that, YouTube's own <a href="https://policies.google.com/privacy" rel="noopener">privacy policy</a> applies.
    </p>

    <h2 id="accounts">Accounts</h2>
    <p>
        One account works for the tier list maker and the quiz generator. If you create one, I store your username,
        your email address (to confirm it's yours and to reset your password) and your password as a one-way hash that
        can't be read back. To confirm your email, a code is sent to it; until you enter the code, your sign-up details
        are kept, and they're deleted soon after the code expires if you don't. Images you upload to your tier lists
        are stored on this server. If you create a share link for a list, anyone who has the link can view that list and its images and videos until you turn the link off. Final Showdowns and group votes store the name you enter and your votes, and a one-way hash of your IP address is kept for one hour when you join a room, to stop room codes being guessed. If you're signed in, the Scale Randomizer
        also saves your progress, settings and presets to your account, so they follow you between devices (signed out,
        they stay in your browser only), and keeps any etudes you choose to save until you delete them. You can ask me to delete your account and everything in it.
    </p>

    <h2 id="contact">Contact form</h2>
    <p>
        Messages sent with the contact form, including the email address you give, are emailed to me through an email
        delivery service. They are not stored on this site.
    </p>

    <h2 id="quiz">Quiz generator</h2>
    <p>
        To write questions, the quiz generator sends the course and topic you choose to an AI provider (Anthropic or
        OpenAI). Your IP address is not sent to them. To limit how many questions anyone can generate, a one-way hash of
        your IP address is kept for 24 hours. So that questions aren't repeated, the ones you've already been asked are
        kept in your session on this server and sent along with the next request. They are deleted soon after your
        session ends.
    </p>
    <p>
        If you rate a question with a thumbs up or down, the rating, the question and its lesson are added to the
        <a href="#stats">visitor stats</a>, under the same visitor ID or daily key as your page views, so your cookie
        choice applies to them too. They are kept for the same time. Removing a rating removes it.
    </p>
    <p>
        Every question the generator writes is saved on this server with its answer, including questions from private
        courses, which I can read, and its text is sent to the AI provider again to find questions that ask the same thing. How many
        people gave it a thumbs up, a thumbs down or a review flag is saved with it, for as long as the question is kept. Those are
        stored under a random value that lasts only for your session, not under your account, visitor ID or IP address.
        Your answers, scores and the lessons you mark as read stay in your browser and are never sent to this site.
    </p>
    <p>
        If you're signed in, you can comment on a question. Your comment is shown with your username and the date to
        anyone who answers that question or another wording of it. You can delete it when you see it under a question, or ask me to; deleting
        your account deletes all your comments. Deleting a course deletes its questions and everything saved with them.
    </p>
    <p>
        If you're signed in, you can make your own quiz courses by pasting text. The course (its title, description and
        text) is stored on this server under your account until you delete it, and so are pictures you add to its lessons, which are
        saved without hidden details such as where a photo was taken. A private course can only be opened by
        you. A public course can be opened by anyone, who can read its full text and see its pictures, and is shown on the quiz page's list of public courses with its title and description, without your username. When someone takes
        a quiz on a course, that course's text is sent to the AI provider to write the questions, as above.
    </p>
    <p>
        If you're signed in, you can bookmark lessons and write notes on them. They are stored on this server under your account. Other
        visitors and the course's author can't see them, and they are not sent to the AI provider. Your notes are kept until you delete them
        or your account, even if the course they are about is deleted.
    </p>
    <p>
        You can also have a course written for you. The topic you type, and the outline as you edit it, are sent to the AI
        provider (Anthropic or OpenAI) without your username, email address or IP address. The draft is stored under your account until you
        save it as a course or delete it, or until 30 days pass without a change. To limit how much anyone can generate, a record of
        each request (your account and the time, not the topic) is kept for a day.
    </p>
    <p>
        Pictures can also be found for your course on Wikimedia Commons. The lesson's text is sent to the AI provider, which suggests what
        to search for and picks from what is found; this server then sends the search words, or words you search for yourself, to
        Wikimedia. Neither gets your username, email address or IP address. Chosen pictures are copied to this server, so reading a lesson
        never contacts Wikimedia. A record of each search (your account and the time) is kept for a day.
    </p>

    <h2 id="feedback">Feedback from my other software and this site</h2>
    <p>
        Some of my apps, and the Scale Randomizer page on this site, have a "Send feedback" form that sends to this site.
        On the Scale Randomizer page it sends your message, the kind of feedback, which tab was open, whether you were
        viewing bass or treble clef, and an email address only if you choose to give one.
        For my apps, the details below apply. What you choose to send is stored on this
        server: your message, the product and version, details about your device and the app (such as
        the operating system and which parts of the app were open), any email address you give, and any screenshots or
        log files you attach. Each app shows you what will be sent first. Please don't include passwords or other
        sensitive information in a screenshot or log. Only I can read it. Screenshots and log files are deleted after 90
        days; the written feedback is kept until I delete it. To limit abuse, a one-way hash of your IP
        address is kept for 24 hours. To have your feedback deleted, <a href="#contact">contact me</a>.
    </p>

    <h2 id="donations">Donations</h2>
    <p>
        If you donate, you are sent to Stripe's own payment page, which collects your card or bank details and your email
        address under <a href="https://stripe.com/privacy" rel="noopener">Stripe's privacy policy</a>. This site never
        sees or stores your card details. It keeps only a record of the gift (the amount, whether it is one-time or
        monthly, its status, a random reference and the date), with nothing that names you, and Stripe tells it when
        the payment succeeds. To limit abuse, a one-way hash of your IP address is kept for one hour when you start a
        donation. Stripe may set its own cookies on its pages. Donation records are kept for my accounts. To cancel a
        monthly gift, use the link in your Stripe receipt email, or <a href="#contact">contact me</a>.
    </p>

    <h2 id="cloudflare">Cloudflare and server logs</h2>
    <p>
        The site runs behind Cloudflare, which protects it from attacks and delivers pages faster. Cloudflare handles
        every request, including your IP address, and tells the site which country you're in. Some forms use Cloudflare
        Turnstile to check that you're not a bot. See <a href="https://www.cloudflare.com/privacypolicy/" rel="noopener">Cloudflare's privacy policy</a>.
        The web server also keeps standard technical logs, which include IP addresses, for security and troubleshooting,
        for a short time.
    </p>

    <h2 id="rights">Your rights</h2>
    <p>
        You can ask what I hold about you, ask me to correct it, or ask me to delete it, using <strong>Contact me</strong>.
        For visitor stats, tell me your IP address and roughly when you visited. The legal basis is your consent for the
        visitor cookie and stored IP addresses, my legitimate interest in running and securing the site for anonymous
        stats and logs, and providing the service you asked for in the case of accounts. If you're in the EU or UK, you
        can also complain to your data protection authority.
    </p>

    <h2 id="changes">Changes</h2>
    <p>If this policy changes, the date at the top changes too.</p>
</article>
