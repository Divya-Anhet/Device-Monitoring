package com.company.deviceagent

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class EnterpriseSecurityTest {
    @Test
    fun unsupportedUsbHardwareReportsHardwareUnsupportedWhenDisableRequested() {
        var setCalls = 0
        val (observed, error) = applyUsbDataRestriction(
            disable = true,
            supported = false,
            setEnabled = { setCalls++ },
            isEnabled = { true }
        )
        assertNull(observed)
        assertEquals("disable_usb_data:hardware_unsupported", error)
        assertEquals(0, setCalls)
    }

    @Test
    fun unsupportedUsbHardwareRemainsCompliantWhenRestrictionIsOff() {
        val (observed, error) = applyUsbDataRestriction(
            disable = false,
            supported = false,
            setEnabled = { error("Should not be called when unsupported") },
            isEnabled = { true }
        )
        assertEquals(false, observed)
        assertNull(error)
    }

    @Test
    fun supportedUsbHardwareEnforcesAndVerifiesBothDisableAndEnable() {
        var usbEnabled = true
        val (disabledObserved, disabledError) = applyUsbDataRestriction(
            disable = true,
            supported = true,
            setEnabled = { usbEnabled = it },
            isEnabled = { usbEnabled }
        )
        assertEquals(true, disabledObserved)
        assertNull(disabledError)
        assertEquals(false, usbEnabled)

        val (enabledObserved, enabledError) = applyUsbDataRestriction(
            disable = false,
            supported = true,
            setEnabled = { usbEnabled = it },
            isEnabled = { usbEnabled }
        )
        assertEquals(false, enabledObserved)
        assertNull(enabledError)
        assertEquals(true, usbEnabled)
    }

    @Test
    fun supportedUsbHardwareReportsStateMismatchIfPlatformIgnoresDisable() {
        val (observed, error) = applyUsbDataRestriction(
            disable = true,
            supported = true,
            setEnabled = { /* platform refused silently */ },
            isEnabled = { true }
        )
        assertEquals(false, observed)
        assertEquals("disable_usb_data:state_mismatch", error)
    }
}
