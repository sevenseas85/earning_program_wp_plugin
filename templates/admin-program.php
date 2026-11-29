<?php
/** Program selector shared by the Campaign, Enrollments, Sales and Rewards screens. */
defined('ABSPATH') || exit;
?>
<p>
  <label><strong>Program</strong>
    <select x-model="campaignId" @change="pickProgram()">
      <template x-for="c in programs" :key="c.id"><option :value="String(c.id)" :selected="String(c.id)===campaignId" x-text="c.name + ' (' + c.status + ')'"></option></template>
    </select>
  </label>
</p>
