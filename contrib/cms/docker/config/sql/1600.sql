-- Applied once to site 1600 (eis, moved from trisquel) by the prelaunch settings hook (20-cms-site-settings).
-- RRMC Charges step 6: the reading doctor's user, and RRMC's outpatient (POS 22) and inpatient (POS 21) facilities.
REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES ('rrmc_charges_reading_doctor_user', 0, '5000');
REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES ('rrmc_charges_outpatient_facility', 0, '4');
REPLACE INTO globals (gl_name, gl_index, gl_value) VALUES ('rrmc_charges_inpatient_facility', 0, '5');
