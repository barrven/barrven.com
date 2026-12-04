<?php
declare(strict_types=1);
?>
<section class="hero">
    <p class="eyebrow">IT professional &middot; Musician</p>
    <h1>Hi, I'm <span class="gradient-text">Barrven</span>.</h1>
    <p class="lede">
        I'm an IT generalist, automations developer, and professional
        trombonist. I have five years in IT support and systems administration,
        seven years building software, and twenty years performing. Whether I'm
        resolving a ticket, scripting a workflow, or playing a concert, I
        enjoy solving problems and doing the job well.
    </p>
    <div class="btn-row">
        <button type="button" class="btn" id="contactOpen">Contact me</button>
        <a href="<?= e(url('/projects')) ?>" class="btn">See my projects &rarr;</a>
    </div>
</section>

<div class="dialog-overlay" id="contactDialog" hidden>
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="contactTitle">
        <div class="dialog-header">
            <h2 id="contactTitle">Contact me</h2>
            <button type="button" class="dialog-close" data-close-dialog aria-label="Close">&times;</button>
        </div>
        <form id="contactForm" data-url="<?= e(url('/contact')) ?>">
            <div class="field">
                <label for="contactName">Name</label>
                <input class="input" type="text" id="contactName" name="name" maxlength="100" required autocomplete="name">
            </div>
            <div class="field">
                <label for="contactEmail">Email</label>
                <input class="input" type="email" id="contactEmail" name="email" maxlength="200" required autocomplete="email">
            </div>
            <div class="field">
                <label for="contactPhone">Phone (optional)</label>
                <input class="input" type="tel" id="contactPhone" name="phone" maxlength="50" autocomplete="tel">
            </div>
            <div class="field">
                <label for="contactMessage">Message</label>
                <textarea class="input" id="contactMessage" name="message" rows="5" maxlength="5000" required></textarea>
            </div>
            <div class="field" id="contactCaptcha" data-sitekey="<?= e($turnstileKey ?? '') ?>"></div>
            <div class="contact-hp"aria-hidden="true">
                <label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
            </div>
            <p class="alert alert-error" data-form-error hidden></p>
            <p class="alert alert-success" data-form-success hidden>Thanks! Your message has been sent.</p>
            <button type="submit" class="btn btn-block">Send message</button>
        </form>
    </div>
</div>

<section class="home-section">
    <h2 class="section-title">What I do</h2>
    <div class="card-grid">
        <div class="card">
            <h3>Support</h3>
            <p>Service desk and customer-focused troubleshooting, built on years of tutoring and helping people one-on-one.</p>
        </div>
        <div class="card">
            <h3>Systems admin</h3>
            <p>Keeping IT environments running smoothly, and automating operations so the routine work takes care of itself.</p>
        </div>
        <div class="card">
            <h3>Software development</h3>
            <p>Computer Programmer Analyst graduate (George Brown College, 3.9 GPA) who builds small, useful apps like the ones on this site.</p>
        </div>
        <div class="card">
            <h3>Music</h3>
            <p>Professional trombonist and teacher: principal baritone of Hannaford Street Silver Band, a member of iTromboni, and a performer in orchestral, brass band, and Latin/salsa settings.</p>
        </div>
    </div>
</section>

<section class="home-section">
    <h2 class="section-title">My path</h2>
    <ol class="timeline">
        <li>
            <span class="timeline-year">2012</span>
            <div>
                <h3>Bachelor of Music Performance (Honors), University of Toronto</h3>
                <p>Graduated with honours and began working as a professional musician, joining the trombone quintet iTromboni the same year.</p>
            </div>
        </li>
        <li>
            <span class="timeline-year">2016</span>
            <div>
                <h3>Principal baritone, Hannaford Street Silver Band</h3>
                <p>Joined Canada's premier professional brass band and later appeared on its recording <em>Journey in Brass</em> (2017). I also began teaching private brass lessons at Cosmo Music, which I did until 2023.</p>
            </div>
        </li>
        <li>
            <span class="timeline-year">2018</span>
            <div>
                <h3>Computer Programmer Analyst, George Brown College</h3>
                <p>Chose to challenge myself with a career change. Worked for the college as an English tutor and as a peer tutor in the IT department, which built my customer service skills. The discipline and people skills I learned as a musician served me well.</p>
            </div>
        </li>
        <li>
            <span class="timeline-year">2021</span>
            <div>
                <h3>Graduated with a 3.9 GPA, joined DRIAS</h3>
                <p>Started on the help desk, resolving 200+ tickets a month with a 97% satisfaction rating. Music stayed a constant alongside the IT career: I kept performing professionally and teaching brass throughout.</p>
            </div>
        </li>
        <li>
            <span class="timeline-year">2022</span>
            <div>
                <h3>Technical Support Analyst</h3>
                <p>Moved into Tier 2 support and systems administration: Microsoft 365 and Azure AD, MFA and VPN rollouts, and VMware server migrations. I also began scripting away repetitive work.</p>
            </div>
        </li>
        <li>
            <span class="timeline-year">2024</span>
            <div>
                <h3>Automations Developer</h3>
                <p>Moved into a dedicated development role, writing and documenting 150+ PowerShell, VBA, and Python scripts for file transfers and encryption, plus SQL reporting and QA testing alongside developers.</p>
            </div>
        </li>
        <li>
            <span class="timeline-year">2025</span>
            <div>
                <h3>CompTIA A+ and a busy stage</h3>
                <p>Earned my CompTIA A+ certification. Through it all I've kept performing, including a featured spot at the Salsa on St. Clair festival and tours with iTromboni and the New York Staff Band, from Atlantic Canada and BC to Australia.</p>
            </div>
        </li>
    </ol>
</section>

<section class="home-section">
    <div class="card callout">
        <h3>Away from the keyboard</h3>
        <p>When I'm not working or making music, you'll find me playing sports, hitting the gym, or spending time with my family as a husband and father. Additional roles include son, brother, uncle and nephew!</p>
    </div>
</section>
